<?php

namespace App\Services;

use App\Enums\EmailStepOutcome;
use App\Enums\EnrollmentExitReason;
use App\Enums\SequenceStatus;
use App\Models\Contact;
use App\Models\ContactMail;
use App\Models\MailList;
use App\Models\Sequence;
use App\Models\SequenceStep;
use App\Models\Tag;
use App\Models\VisualAutomation;
use App\Models\VisualAutomationContactStep;
use App\Models\VisualAutomationEnrollment;
use App\Support\Tenant;
use App\Support\VisualAutomationReentry;
use App\Support\VisualAutomationWorkflowValidator;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\LazyCollection;
use Throwable;

class VisualAutomationEngine
{
    /**
     * The minutes between two polls of a step that waits for a sequence. The
     * `ContactSequenceFinished` listener advances the step at once. The poll
     * is only a safety net for a missed event.
     */
    public const SEQUENCE_RECHECK_MINUTES = 60;

    /**
     * The longest random delay that the engine adds to each sequence poll.
     * The polls of contacts that enrolled at the same time then do not all
     * fall in the same minute.
     */
    public const SEQUENCE_RECHECK_JITTER_MINUTES = 10;

    /**
     * A step stays in `processing` only while one worker runs it. If a worker
     * dies, the step stays in that status. After this time, the engine sets
     * the step back to `pending`, so that the next run does the step again.
     */
    public const STALE_PROCESSING_MINUTES = 15;

    /**
     * A start_automation step does not enroll a contact in a target that the
     * contact entered in this time. Re-entry lets a contact enter again at
     * once, so this guard stops two automations that start each other.
     */
    public const START_AUTOMATION_GUARD_MINUTES = 10;

    /**
     * The longest chain of start_automation steps. A trigger gives depth 0,
     * and each start adds 1. A start above this depth is skipped, so a loop
     * with long waits stops too.
     */
    public const MAX_START_DEPTH = 5;

    /**
     * After a temporary SES problem, a send_email step waits this time and
     * then runs again. The mail row stays pending, so the email is not lost.
     */
    public const EMAIL_RETRY_MINUTES = 1;

    /**
     * The number of enrollment ids that the engine reads in one query.
     */
    private const ENROLLMENT_ID_CHUNK = 1000;

    /**
     * The ContactMail statuses that end the wait for the last sequence step.
     * The sequence will not deliver this mail.
     */
    private const FINAL_MAIL_STATUSES = ['skipped', 'failed', 'bounced', 'rejected'];

    /**
     * The statuses of a step that is not done yet.
     */
    private const OPEN_STEP_STATUSES = [
        VisualAutomationContactStep::STATUS_PENDING,
        VisualAutomationContactStep::STATUS_PROCESSING,
        VisualAutomationContactStep::STATUS_WAITING,
    ];

    /**
     * The maximum number of passes over the pending steps in one run.
     */
    private const MAX_PENDING_PASSES = 100;

    /**
     * The model of the target of each action type that has a target.
     *
     * @var array<string, class-string<Tag|MailList|Sequence|VisualAutomation>>
     */
    private const ACTION_TARGETS = [
        'add_tag' => Tag::class,
        'remove_tag' => Tag::class,
        'add_list' => MailList::class,
        'remove_list' => MailList::class,
        'add_sequence' => Sequence::class,
        'remove_from_sequence' => Sequence::class,
        'start_automation' => VisualAutomation::class,
    ];

    public function __construct(
        private readonly VisualAutomationActions $actions,
        private readonly VisualAutomationConditionEvaluator $conditions,
        private readonly VisualAutomationEmailSender $emailSender,
        private readonly VisualAutomationGoalChecker $goals,
    ) {}

    /**
     * Enroll a contact into a visual automation and start at the first steps
     * after the trigger. A workflow can have more than one trigger. The
     * contact starts only at the steps of the given trigger, or of the first
     * trigger when none is given. The automation must be live, and the
     * contact must be a subscribed contact of the same client. The re-entry
     * setting of the automation decides if an earlier enrollment stops this
     * one. The unique index on the active enrollments stops a second enroll
     * that runs at the same time. A start_automation step gives the depth
     * of its chain. A trigger gives depth 0.
     *
     * @param  array<string, mixed>|null  $trigger
     */
    public function enroll(VisualAutomation $automation, Contact $contact, ?array $trigger = null, int $startDepth = 0): ?VisualAutomationEnrollment
    {
        $trigger ??= $automation->triggerNode();

        if (! $this->canEnroll($automation, $contact) || ($trigger['type'] ?? null) !== 'trigger') {
            return null;
        }

        if ((new VisualAutomationReentry)->blocksEnrollment($automation, $contact)) {
            return null;
        }

        try {
            return DB::transaction(fn (): VisualAutomationEnrollment => $this->createEnrollment($automation, $contact, (string) $trigger['id'], $startDepth));
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    private function canEnroll(VisualAutomation $automation, Contact $contact): bool
    {
        return $automation->status === VisualAutomation::STATUS_LIVE
            && (int) $automation->client_id === (int) $contact->client_id
            && $contact->unsubscribed_at === null;
    }

    /**
     * Create the enrollment and one pending step for each node after the trigger.
     * An enrollment with no first step is complete at once.
     */
    private function createEnrollment(VisualAutomation $automation, Contact $contact, string $triggerId, int $startDepth): VisualAutomationEnrollment
    {
        $enrollment = $automation->enrollments()->create([
            'contact_id' => $contact->id,
            'status' => 'active',
            'start_depth' => $startDepth,
            'enrolled_at' => now(),
        ]);

        $edges = $automation->outgoingEdges($triggerId);

        if ($this->createPendingSteps($enrollment, $edges) === 0) {
            $this->checkEnrollmentCompletion($enrollment);
        }

        return $enrollment;
    }

    /**
     * Process all pending and ready-to-resume steps across all active enrollments.
     */
    public function processAllPending(): int
    {
        $this->releaseStaleProcessingSteps();

        $processed = 0;

        foreach ($this->findProcessableEnrollmentIds()->chunk(100) as $enrollmentIds) {
            $enrollments = VisualAutomationEnrollment::query()
                ->with([
                    'visualAutomation' => fn ($q) => $q->withoutGlobalScopes(),
                    'contact' => fn ($q) => $q->withoutGlobalScopes(),
                ])
                ->findMany($enrollmentIds->values()->all());

            foreach ($enrollments as $enrollment) {
                $processed += Tenant::run($enrollment->visualAutomation->client_id, fn (): int => $this->processEnrollment($enrollment));
            }
        }

        return $processed;
    }

    /**
     * Set the steps that a dead worker left in `processing` back to `pending`.
     */
    private function releaseStaleProcessingSteps(): void
    {
        VisualAutomationContactStep::query()
            ->where('status', VisualAutomationContactStep::STATUS_PROCESSING)
            ->where('updated_at', '<', now()->subMinutes(self::STALE_PROCESSING_MINUTES))
            ->update(['status' => VisualAutomationContactStep::STATUS_PENDING]);
    }

    /**
     * Get IDs of enrollments that have steps ready to process, then the IDs
     * of the enrollments whose contact meets a goal or an exit condition. An
     * id can come two times. The ids come in chunks, so a large backlog does
     * not fill the memory.
     *
     * @return LazyCollection<int, int>
     */
    public function findProcessableEnrollmentIds(): LazyCollection
    {
        return $this->processableEnrollmentIdsQuery()
            ->lazyById(self::ENROLLMENT_ID_CHUNK, 'steps.enrollment_id', 'enrollment_id')
            ->map(fn (object $row): int => (int) $row->enrollment_id)
            ->concat($this->goals->enrollmentIdsToEnd());
    }

    /**
     * The ids of the active enrollments of live automations that have a due
     * step, for every client. The query starts at the due steps, so it uses
     * the (status, wait_until) and (status, next_check_at) indexes. The cron
     * reads the ids with no tenant, and each enrollment is then processed as
     * the client of its automation.
     */
    private function processableEnrollmentIdsQuery(): QueryBuilder
    {
        return DB::table('visual_automation_contact_steps as steps')
            ->join('visual_automation_enrollments as enrollments', 'enrollments.id', '=', 'steps.enrollment_id')
            ->join('visual_automations as automations', 'automations.id', '=', 'enrollments.visual_automation_id')
            ->where('enrollments.status', 'active')
            ->where('automations.status', VisualAutomation::STATUS_LIVE)
            ->where(fn (QueryBuilder $due) => $due
                ->where('steps.status', VisualAutomationContactStep::STATUS_PENDING)
                ->orWhere(fn (QueryBuilder $w) => $w
                    ->where('steps.status', VisualAutomationContactStep::STATUS_WAITING)
                    ->where('steps.wait_until', '<=', now())
                )
                ->orWhere(fn (QueryBuilder $w) => $this->dueSequenceWaits($w, 'steps'))
            )
            ->distinct()
            ->select('steps.enrollment_id');
    }

    /**
     * The steps that wait for a sequence and are due for a poll. They have
     * no wait_until. After each poll, next_check_at moves one interval ahead.
     *
     * @template TQuery of Builder<VisualAutomationContactStep>|QueryBuilder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    private function dueSequenceWaits(Builder|QueryBuilder $query, string $table = 'visual_automation_contact_steps'): Builder|QueryBuilder
    {
        return $query
            ->where("{$table}.status", VisualAutomationContactStep::STATUS_WAITING)
            ->whereNull("{$table}.wait_until")
            ->where(fn ($w) => $w->whereNull("{$table}.next_check_at")->orWhere("{$table}.next_check_at", '<=', now()));
    }

    /**
     * Process steps for a single enrollment.
     */
    public function processEnrollment(VisualAutomationEnrollment $enrollment): int
    {
        if ($enrollment->status !== 'active') {
            return 0;
        }

        $enrollment->loadMissing(['visualAutomation', 'contact']);
        $automation = $enrollment->visualAutomation;
        $contact = $enrollment->contact;

        if (! $automation || ! $contact || $this->endsNow($enrollment, $automation, $contact)) {
            return 0;
        }

        return $this->resumeFinishedDelays($enrollment, $automation)
            + $this->pollSequenceWaits($enrollment, $automation, $contact)
            + $this->processPendingSteps($enrollment, $automation, $contact);
    }

    /**
     * End the enrollment when the contact unsubscribed, met a goal or met an
     * exit condition. The engine checks before each run and before each
     * pending step, so an action that reaches a goal stops the next step.
     */
    private function endsNow(VisualAutomationEnrollment $enrollment, VisualAutomation $automation, Contact $contact): bool
    {
        if ($contact->unsubscribed_at) {
            $this->cancelEnrollment($enrollment);

            return true;
        }

        $reason = $this->goals->exitReason($automation, $contact);

        if ($reason !== null) {
            $this->cancelEnrollment($enrollment, $reason);
        }

        return $reason !== null;
    }

    /**
     * Phase 1: complete each delay whose wait_until has passed.
     */
    private function resumeFinishedDelays(VisualAutomationEnrollment $enrollment, VisualAutomation $automation): int
    {
        $readyDelays = $enrollment->steps()
            ->where('status', VisualAutomationContactStep::STATUS_WAITING)
            ->where('wait_until', '<=', now())
            ->get();

        foreach ($readyDelays as $step) {
            if ($this->isEmailRetry($automation, $step)) {
                $step->update(['status' => VisualAutomationContactStep::STATUS_PENDING, 'wait_until' => null]);

                continue;
            }

            $this->completeAndAdvance($step, $enrollment, $automation);
        }

        return $readyDelays->count();
    }

    /**
     * A send_email step waits only after a temporary SES problem. When the
     * wait ends, the step is pending again, and phase 3 sends the email.
     */
    private function isEmailRetry(VisualAutomation $automation, VisualAutomationContactStep $step): bool
    {
        $node = $automation->findNode($step->node_id);

        return ($node['type'] ?? null) === 'action' && ($node['data']['action_type'] ?? null) === 'send_email';
    }

    /**
     * Phase 2: the safety net for a missed `ContactSequenceFinished` event.
     * Advance each due add_sequence step whose sequence is finished. A node
     * that names no sequence has nothing to wait for, so its step advances
     * too. Poll a step that still waits again after SEQUENCE_RECHECK_MINUTES.
     */
    private function pollSequenceWaits(VisualAutomationEnrollment $enrollment, VisualAutomation $automation, Contact $contact): int
    {
        $processed = 0;

        foreach ($this->dueSequenceWaits($enrollment->steps()->getQuery())->get() as $step) {
            $node = $automation->findNode($step->node_id);
            $value = $node['data']['value'] ?? null;

            if (! $node) {
                $this->skipStep($step, $enrollment);
                $processed++;
            } elseif ($value === null || $this->shouldAdvancePastSequence($contact, (int) $value)) {
                $this->completeAndAdvance($step, $enrollment, $automation);
                $processed++;
            } else {
                $step->update(['next_check_at' => $this->nextSequenceCheck()]);
            }
        }

        return $processed;
    }

    /**
     * Phase 3: process each pending step. A step can create new pending
     * steps, so repeat until no pending step is left. Each node runs once per
     * enrollment, so MAX_PENDING_PASSES is only a safety limit.
     */
    private function processPendingSteps(VisualAutomationEnrollment $enrollment, VisualAutomation $automation, Contact $contact): int
    {
        $processed = 0;

        for ($pass = 0; $pass < self::MAX_PENDING_PASSES && $enrollment->status === 'active'; $pass++) {
            $pendingSteps = $enrollment->steps()
                ->where('status', VisualAutomationContactStep::STATUS_PENDING)
                ->get();

            if ($pendingSteps->isEmpty()) {
                break;
            }

            foreach ($pendingSteps as $step) {
                $contact->refresh();
                if ($this->endsNow($enrollment, $automation, $contact)) {
                    return $processed;
                }

                $this->processStep($step, $enrollment);
                $processed++;
            }
        }

        return $processed;
    }

    private function completeAndAdvance(VisualAutomationContactStep $step, VisualAutomationEnrollment $enrollment, VisualAutomation $automation): void
    {
        $step->update([
            'status' => VisualAutomationContactStep::STATUS_COMPLETED,
            'processed_at' => now(),
        ]);

        $this->advanceToNextNodes($step, $enrollment, $automation, $step->node_id);
    }

    private function nextSequenceCheck(): CarbonInterface
    {
        return now()
            ->addMinutes(self::SEQUENCE_RECHECK_MINUTES)
            ->addSeconds(random_int(0, self::SEQUENCE_RECHECK_JITTER_MINUTES * 60));
    }

    /**
     * Process a single pending step. Two workers can run the same enrollment
     * at the same time, so the step runs only if this worker claims it. If
     * the step fails, it is pending again, and the next run tries it again.
     */
    public function processStep(VisualAutomationContactStep $step, ?VisualAutomationEnrollment $enrollment = null): void
    {
        if (! $this->claimStep($step)) {
            return;
        }

        try {
            $this->runClaimedStep($step, $enrollment);
        } catch (Throwable $exception) {
            $this->releaseStep($step);

            throw $exception;
        }
    }

    /**
     * Move the step from pending to processing in one UPDATE. The database
     * lets only one UPDATE change the pending row, so only one worker gets
     * the step. The in-memory status can be old, so the UPDATE checks it.
     */
    private function claimStep(VisualAutomationContactStep $step): bool
    {
        $claimed = VisualAutomationContactStep::query()
            ->whereKey($step->id)
            ->where('status', VisualAutomationContactStep::STATUS_PENDING)
            ->update(['status' => VisualAutomationContactStep::STATUS_PROCESSING]);

        if ($claimed === 0) {
            return false;
        }

        $step->setAttribute('status', VisualAutomationContactStep::STATUS_PROCESSING)->syncOriginalAttribute('status');

        return true;
    }

    /**
     * Put a claimed step back to pending after a failure.
     */
    private function releaseStep(VisualAutomationContactStep $step): void
    {
        VisualAutomationContactStep::query()
            ->whereKey($step->id)
            ->where('status', VisualAutomationContactStep::STATUS_PROCESSING)
            ->update(['status' => VisualAutomationContactStep::STATUS_PENDING]);

        $step->setAttribute('status', VisualAutomationContactStep::STATUS_PENDING)->syncOriginalAttribute('status');
    }

    private function runClaimedStep(VisualAutomationContactStep $step, ?VisualAutomationEnrollment $enrollment): void
    {
        if (! $enrollment) {
            $enrollment = $step->enrollment()->with('visualAutomation', 'contact')->first();
        }

        if (! $enrollment || $enrollment->status !== 'active') {
            $step->update(['status' => VisualAutomationContactStep::STATUS_SKIPPED]);

            return;
        }

        $enrollment->loadMissing(['visualAutomation', 'contact']);
        $automation = $enrollment->visualAutomation;
        $contact = $enrollment->contact;

        if ($contact->unsubscribed_at) {
            $this->cancelEnrollment($enrollment);

            return;
        }

        $node = $automation->findNode($step->node_id);

        match ($node['type'] ?? null) {
            'action' => $this->processActionNode($step, $enrollment, $automation, $contact, $node),
            'delay' => $this->processDelayNode($step, $node),
            'condition' => $this->processConditionNode($step, $enrollment, $automation, $contact, $node),
            default => $this->skipStep($step, $enrollment),
        };
    }

    /**
     * Skip a step whose node is missing or has an unknown type. The step has
     * no next nodes, so the enrollment can be complete now.
     */
    private function skipStep(VisualAutomationContactStep $step, VisualAutomationEnrollment $enrollment): void
    {
        $step->update([
            'status' => VisualAutomationContactStep::STATUS_SKIPPED,
            'processed_at' => now(),
        ]);

        $this->checkEnrollmentCompletion($enrollment);
    }

    private function processActionNode(
        VisualAutomationContactStep $step,
        VisualAutomationEnrollment $enrollment,
        VisualAutomation $automation,
        Contact $contact,
        array $node,
    ): void {
        $data = $node['data'] ?? [];
        $actionType = $data['action_type'] ?? '';
        $value = $data['value'] ?? null;

        if ($value !== null && ! $this->actionTargetExists($contact, $actionType, $value)) {
            $this->skipActionWithMissingTarget($step, $enrollment, $automation, $node);

            return;
        }

        if ($this->runAddedAction($step, $enrollment, $automation, $contact, $node)) {
            return;
        }

        if ($value !== null) {
            match ($actionType) {
                'add_tag' => $contact->syncTags([$value], true),
                'remove_tag' => $contact->detachTags([(int) $value]),
                'add_list' => $contact->syncLists([$value], true),
                'remove_list' => $contact->detachLists([(int) $value]),
                'add_sequence' => $contact->syncSequences([$value], true),
                default => null,
            };
        }

        if ($actionType === 'unsubscribe_contact') {
            $contact->update(['unsubscribed_at' => now()]);

            $this->completeStepAndEndEnrollment($step, $enrollment);

            return;
        }

        // For add_sequence, wait until the sequence finishes before advancing
        if ($actionType === 'add_sequence' && $value !== null) {
            if ($this->shouldAdvancePastSequence($contact, (int) $value)) {
                $step->update([
                    'status' => VisualAutomationContactStep::STATUS_COMPLETED,
                    'processed_at' => now(),
                ]);
                $this->advanceToNextNodes($step, $enrollment, $automation, $node['id']);
            } else {
                $step->update([
                    'status' => VisualAutomationContactStep::STATUS_WAITING,
                    'next_check_at' => $this->nextSequenceCheck(),
                ]);
            }

            return;
        }

        $step->update([
            'status' => VisualAutomationContactStep::STATUS_COMPLETED,
            'processed_at' => now(),
        ]);

        $this->advanceToNextNodes($step, $enrollment, $automation, $node['id']);
    }

    /**
     * Run a start_automation, exit_automation, send_email, webhook,
     * set_attribute or remove_from_sequence action. Returns true when this method finished
     * the step, and false for the other action types.
     *
     * @param  array<string, mixed>  $node
     */
    private function runAddedAction(
        VisualAutomationContactStep $step,
        VisualAutomationEnrollment $enrollment,
        VisualAutomation $automation,
        Contact $contact,
        array $node,
    ): bool {
        $actionType = $node['data']['action_type'] ?? '';

        if ($actionType === 'start_automation') {
            $this->startAutomation($step, $enrollment, $automation, $contact, $node);

            return true;
        }

        if ($actionType === 'exit_automation') {
            $this->completeStepAndEndEnrollment($step, $enrollment);

            return true;
        }

        if ($actionType === 'send_email') {
            $this->sendEmail($step, $enrollment, $automation, $contact, $node);

            return true;
        }

        if (! in_array($actionType, VisualAutomationActions::TYPES, true)) {
            return false;
        }

        if ($this->actions->run($actionType, $automation, $contact, $node)) {
            $this->completeAndAdvance($step, $enrollment, $automation);
        } else {
            $this->skipActionWithWarning($step, $enrollment, $automation, $node, 'A visual automation action has incomplete settings.');
        }

        return true;
    }

    /**
     * Enroll the contact in another live automation of the same client. The
     * re-entry setting of the target decides if an earlier enrollment stops
     * this one. If the contact entered the target in the last
     * START_AUTOMATION_GUARD_MINUTES minutes, the step is skipped. If the
     * new enrollment is deeper than MAX_START_DEPTH starts, the step is also
     * skipped. These two guards stop a loop of automations that start each
     * other.
     *
     * @param  array<string, mixed>  $node
     */
    private function startAutomation(
        VisualAutomationContactStep $step,
        VisualAutomationEnrollment $enrollment,
        VisualAutomation $automation,
        Contact $contact,
        array $node,
    ): void {
        $targetId = (int) ($node['data']['value'] ?? 0);
        $depth = (int) $enrollment->start_depth + 1;
        $target = VisualAutomation::withoutGlobalScopes()
            ->where('client_id', $automation->client_id)
            ->find($targetId);

        $problem = match (true) {
            $target === null || $target->is($automation) => 'A visual automation cannot start itself or a missing automation.',
            $target->status !== VisualAutomation::STATUS_LIVE => 'A visual automation did not start another automation that is not live.',
            $this->enteredRecently($target, $contact) => 'A visual automation did not start an automation that the contact entered in the last '.self::START_AUTOMATION_GUARD_MINUTES.' minutes.',
            $depth > self::MAX_START_DEPTH => 'A visual automation did not start another automation, because the chain of start_automation steps is longer than '.self::MAX_START_DEPTH.'.',
            default => null,
        };

        if ($problem !== null) {
            $this->skipActionWithWarning($step, $enrollment, $automation, $node, $problem, ['target_visual_automation_id' => $targetId, 'start_depth' => $depth]);

            return;
        }

        $this->enroll($target, $contact, startDepth: $depth);
        $this->completeAndAdvance($step, $enrollment, $automation);
    }

    /**
     * Send the email of the node. A sent email continues the workflow. A
     * failed email ends the enrollment, as a failed sequence mail stops the
     * sequence for the contact. A node with no usable email is skipped, like
     * an action with a deleted target. After a temporary problem, the step
     * waits EMAIL_RETRY_MINUTES and runs again.
     *
     * @param  array<string, mixed>  $node
     */
    private function sendEmail(
        VisualAutomationContactStep $step,
        VisualAutomationEnrollment $enrollment,
        VisualAutomation $automation,
        Contact $contact,
        array $node,
    ): void {
        match ($this->emailSender->send($step, $automation, $contact, $node)) {
            EmailStepOutcome::Sent => $this->completeAndAdvance($step, $enrollment, $automation),
            EmailStepOutcome::Failed => $this->cancelEnrollment($enrollment),
            EmailStepOutcome::Missing => $this->skipActionWithWarning($step, $enrollment, $automation, $node, 'A visual automation skipped an email step that has no email.'),
            EmailStepOutcome::Retry => $step->update([
                'status' => VisualAutomationContactStep::STATUS_WAITING,
                'wait_until' => now()->addMinutes(self::EMAIL_RETRY_MINUTES),
            ]),
        };
    }

    private function enteredRecently(VisualAutomation $target, Contact $contact): bool
    {
        return VisualAutomationEnrollment::query()
            ->where('visual_automation_id', $target->id)
            ->where('contact_id', $contact->id)
            ->where('enrolled_at', '>=', now()->subMinutes(self::START_AUTOMATION_GUARD_MINUTES))
            ->exists();
    }

    /**
     * Whether the tag, list or sequence of the action still exists for the
     * client of the contact. An action type without a target always passes.
     */
    private function actionTargetExists(Contact $contact, string $actionType, mixed $value): bool
    {
        $model = self::ACTION_TARGETS[$actionType] ?? null;

        if ($model === null) {
            return true;
        }

        return $model::withoutGlobalScopes()
            ->where('client_id', $contact->client_id)
            ->whereKey((int) $value)
            ->exists();
    }

    /**
     * The user deleted the target of the action after the workflow was saved.
     * Skip the action and continue the workflow, so the enrollment does not stop.
     *
     * @param  array<string, mixed>  $node
     */
    private function skipActionWithMissingTarget(
        VisualAutomationContactStep $step,
        VisualAutomationEnrollment $enrollment,
        VisualAutomation $automation,
        array $node,
    ): void {
        $this->skipActionWithWarning($step, $enrollment, $automation, $node, 'A visual automation action skipped a missing target.', [
            'value' => $node['data']['value'] ?? null,
        ]);
    }

    /**
     * Log why the action did not run, skip the step and continue the workflow.
     *
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $context
     */
    private function skipActionWithWarning(
        VisualAutomationContactStep $step,
        VisualAutomationEnrollment $enrollment,
        VisualAutomation $automation,
        array $node,
        string $message,
        array $context = [],
    ): void {
        Log::warning($message, [
            'visual_automation_id' => $automation->id,
            'enrollment_id' => $enrollment->id,
            'node_id' => $node['id'],
            'action_type' => $node['data']['action_type'] ?? null,
            ...$context,
        ]);

        $step->update([
            'status' => VisualAutomationContactStep::STATUS_SKIPPED,
            'processed_at' => now(),
        ]);

        $this->advanceToNextNodes($step, $enrollment, $automation, $node['id']);
    }

    /**
     * Determine if a contact should advance past an add_sequence step.
     *
     * Returns true if the sequence does not exist or has no live steps, if
     * the contact cannot get mail, if the contact is not in the sequence
     * (the filters rejected it) or completed it, or if the last step will
     * not deliver a mail (delivered, skipped or failed).
     */
    private function shouldAdvancePastSequence(Contact $contact, int $sequenceId): bool
    {
        $sequence = Sequence::find($sequenceId);
        if (! $sequence || $contact->isExcludedFromSending()) {
            return true;
        }

        $isStillInSequence = $contact->sequences()
            ->whereKey($sequenceId)
            ->wherePivotNull('completed_at')
            ->exists();

        if (! $isStillInSequence) {
            return true;
        }

        $liveStepIds = SequenceStep::query()
            ->where('sequence_id', $sequenceId)
            ->where('status', SequenceStatus::Live)
            ->pluck('id');

        if ($liveStepIds->isEmpty()) {
            return true;
        }

        // Check if there are any pending (unsent) mails for steps in this sequence
        $hasPendingMails = ContactMail::query()
            ->where('contact_id', $contact->id)
            ->where('mailable_type', SequenceStep::class)
            ->whereIn('mailable_id', $liveStepIds)
            ->where('status', 'pending')
            ->whereNull('sent_at')
            ->exists();

        if ($hasPendingMails) {
            return false;
        }

        // Check if the last step has been delivered or skipped by its step filters
        $lastStep = SequenceStep::query()
            ->where('sequence_id', $sequenceId)
            ->where('status', SequenceStatus::Live)
            ->orderBy(SequenceStepScheduler::delayInHoursExpression(), 'desc')
            ->orderBy('id', 'desc')
            ->first();

        if (! $lastStep) {
            return true;
        }

        return ContactMail::query()
            ->where('contact_id', $contact->id)
            ->where('mailable_type', SequenceStep::class)
            ->where('mailable_id', $lastStep->id)
            ->where(fn ($query) => $query->whereNotNull('delivered_at')->orWhereIn('status', self::FINAL_MAIL_STATUSES))
            ->exists();
    }

    /**
     * Advance all WAITING add_sequence steps for a contact+sequence that have finished.
     * A paused automation keeps its step waiting, but the poll checks the step
     * at once when the automation is live again.
     */
    public function advanceWaitingSequenceSteps(Contact $contact, Sequence $sequence): void
    {
        $waitingSteps = VisualAutomationContactStep::query()
            ->where('status', VisualAutomationContactStep::STATUS_WAITING)
            ->whereNull('wait_until')
            ->whereHas('enrollment', fn ($query) => $query
                ->where('contact_id', $contact->id)
                ->where('status', 'active')
                ->whereHas('visualAutomation', fn ($automation) => $automation->where('client_id', $contact->client_id)))
            ->with(['enrollment.visualAutomation'])
            ->get();

        foreach ($waitingSteps as $step) {
            $enrollment = $step->enrollment;
            $automation = $enrollment->visualAutomation;
            $node = $automation->findNode($step->node_id);

            if (($node['data']['action_type'] ?? '') !== 'add_sequence' || (int) ($node['data']['value'] ?? 0) !== $sequence->id) {
                continue;
            }

            if ($automation->status !== VisualAutomation::STATUS_LIVE) {
                $step->update(['next_check_at' => null]);

                continue;
            }

            $this->completeAndAdvance($step, $enrollment, $automation);
        }
    }

    /**
     * The save rules limit a delay to one year, but an older workflow can
     * hold a longer delay. A wait after the year 2038 does not fit in a
     * MySQL TIMESTAMP, so the engine also limits the delay. An unknown unit
     * counts as days.
     */
    private function processDelayNode(
        VisualAutomationContactStep $step,
        array $node,
    ): void {
        $data = $node['data'] ?? [];
        $unit = $data['unit'] ?? 'days';
        $unit = is_string($unit) && isset(VisualAutomationWorkflowValidator::MAX_DELAY[$unit]) ? $unit : 'days';
        $duration = min(max((int) ($data['duration'] ?? 1), 1), VisualAutomationWorkflowValidator::MAX_DELAY[$unit]);

        $waitUntil = match ($unit) {
            'minutes' => now()->addMinutes($duration),
            'hours' => now()->addHours($duration),
            default => now()->addDays($duration),
        };

        $step->update([
            'status' => VisualAutomationContactStep::STATUS_WAITING,
            'wait_until' => $waitUntil,
        ]);
    }

    private function processConditionNode(
        VisualAutomationContactStep $step,
        VisualAutomationEnrollment $enrollment,
        VisualAutomation $automation,
        Contact $contact,
        array $node,
    ): void {
        $data = $node['data'] ?? [];
        $conditionType = $data['condition_type'] ?? '';
        $value = $data['value'] ?? null;

        $result = $this->conditions->handles($conditionType)
            ? $this->conditions->evaluate($conditionType, $contact, $data, $enrollment, $node['id'])
            : $this->evaluateCondition($contact, $conditionType, $value);
        $branch = $result ? 'yes' : 'no';

        $step->update([
            'status' => VisualAutomationContactStep::STATUS_COMPLETED,
            'processed_at' => now(),
        ]);

        $edges = $automation->outgoingEdges($node['id'], $branch);

        if ($this->createPendingSteps($enrollment, $edges) === 0) {
            $this->checkEnrollmentCompletion($enrollment);
        }
    }

    private function evaluateCondition(Contact $contact, string $conditionType, mixed $value): bool
    {
        if ($value === null) {
            return false;
        }

        return match ($conditionType) {
            'has_tag' => $contact->tags()->where('tags.id', $value)->exists(),
            'not_has_tag' => ! $contact->tags()->where('tags.id', $value)->exists(),
            'in_list' => $contact->lists()->where('lists.id', $value)->exists(),
            'not_in_list' => ! $contact->lists()->where('lists.id', $value)->exists(),
            'subscribed_to_topic' => $contact->topics()
                ->where('topics.id', $value)
                ->whereNull('contact_topic.unsubscribed_at')
                ->exists(),
            'not_subscribed_to_topic' => ! $contact->topics()
                ->where('topics.id', $value)
                ->whereNull('contact_topic.unsubscribed_at')
                ->exists(),
            'in_sequence' => $contact->sequences()->where('sequences.id', $value)->exists(),
            'not_in_sequence' => ! $contact->sequences()->where('sequences.id', $value)->exists(),
            default => false,
        };
    }

    private function advanceToNextNodes(
        VisualAutomationContactStep $step,
        VisualAutomationEnrollment $enrollment,
        VisualAutomation $automation,
        string $nodeId,
    ): void {
        $edges = $automation->outgoingEdges($nodeId);

        if ($this->createPendingSteps($enrollment, $edges) === 0) {
            $this->checkEnrollmentCompletion($enrollment);
        }
    }

    /**
     * Create one pending step for each distinct edge target. A node that
     * already has a step for this enrollment gets no second step.
     *
     * @param  array<int, array<string, mixed>>  $edges
     * @return int The number of new steps.
     */
    private function createPendingSteps(VisualAutomationEnrollment $enrollment, array $edges): int
    {
        $created = 0;

        foreach (array_unique(array_column($edges, 'target')) as $nodeId) {
            $step = $enrollment->steps()->createOrFirst(
                ['node_id' => $nodeId],
                ['status' => VisualAutomationContactStep::STATUS_PENDING],
            );

            if ($step->wasRecentlyCreated) {
                $created++;
            }
        }

        return $created;
    }

    private function checkEnrollmentCompletion(VisualAutomationEnrollment $enrollment): void
    {
        $hasActiveSteps = $enrollment->steps()
            ->whereIn('status', self::OPEN_STEP_STATUSES)
            ->exists();

        if (! $hasActiveSteps) {
            $enrollment->update([
                'status' => 'completed',
                'completed_at' => now(),
            ]);
        }
    }

    /**
     * Complete the step, then end the enrollment at once.
     */
    private function completeStepAndEndEnrollment(VisualAutomationContactStep $step, VisualAutomationEnrollment $enrollment): void
    {
        $step->update([
            'status' => VisualAutomationContactStep::STATUS_COMPLETED,
            'processed_at' => now(),
        ]);

        $this->cancelEnrollment($enrollment);
    }

    /**
     * Complete the enrollment and skip all remaining steps. One UPDATE ends
     * the enrollment only while it is active, so when two workers end it at
     * the same time, only the first one sets the end time and the reason.
     */
    private function cancelEnrollment(VisualAutomationEnrollment $enrollment, ?EnrollmentExitReason $reason = null): void
    {
        $attributes = [
            'status' => 'completed',
            'completed_at' => now(),
            'active_contact_id' => null,
            'exit_reason' => $reason,
        ];

        $ended = VisualAutomationEnrollment::query()
            ->whereKey($enrollment->id)
            ->where('status', 'active')
            ->update([...$attributes, 'exit_reason' => $reason?->value]);

        if ($ended === 0) {
            $enrollment->setAttribute('status', 'completed')->syncOriginalAttribute('status');

            return;
        }

        $enrollment->steps()
            ->whereIn('status', self::OPEN_STEP_STATUSES)
            ->update([
                'status' => VisualAutomationContactStep::STATUS_SKIPPED,
                'processed_at' => now(),
            ]);

        $enrollment->forceFill($attributes)->syncOriginal();
    }
}

<?php

namespace App\Services;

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
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\LazyCollection;

class VisualAutomationEngine
{
    /**
     * The minutes between two polls of a step that waits for a sequence. The
     * `ContactSequenceFinished` listener advances the step at once. The poll
     * is only a safety net for a missed event.
     */
    public const SEQUENCE_RECHECK_MINUTES = 60;

    /**
     * The ContactMail statuses that end the wait for the last sequence step.
     * The sequence will not deliver this mail.
     */
    private const FINAL_MAIL_STATUSES = ['skipped', 'failed', 'bounced', 'rejected'];

    /**
     * The maximum number of passes over the pending steps in one run.
     */
    private const MAX_PENDING_PASSES = 100;

    /**
     * The model of the target of each action type that has a target.
     *
     * @var array<string, class-string<Tag|MailList|Sequence>>
     */
    private const ACTION_TARGETS = [
        'add_tag' => Tag::class,
        'remove_tag' => Tag::class,
        'add_list' => MailList::class,
        'remove_list' => MailList::class,
        'add_sequence' => Sequence::class,
    ];

    /**
     * Enroll a contact into a visual automation and start at the trigger's first child node.
     * The automation must be live, and the contact must be a subscribed contact of the same client.
     */
    public function enroll(VisualAutomation $automation, Contact $contact): ?VisualAutomationEnrollment
    {
        if (! $this->canEnroll($automation, $contact)) {
            return null;
        }

        if ($automation->enrollments()->where('contact_id', $contact->id)->exists()) {
            return null;
        }

        try {
            return DB::transaction(fn (): VisualAutomationEnrollment => $this->createEnrollment($automation, $contact));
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
    private function createEnrollment(VisualAutomation $automation, Contact $contact): VisualAutomationEnrollment
    {
        $enrollment = $automation->enrollments()->create([
            'contact_id' => $contact->id,
            'status' => 'active',
            'enrolled_at' => now(),
        ]);

        $trigger = $automation->triggerNode();
        $edges = $trigger ? $automation->outgoingEdges($trigger['id']) : [];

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
        $processed = 0;

        foreach ($this->processableEnrollmentsQuery()->cursor() as $enrollment) {
            $enrollment->load([
                'visualAutomation' => fn ($q) => $q->withoutGlobalScopes(),
                'contact' => fn ($q) => $q->withoutGlobalScopes(),
            ]);

            $processed += Tenant::run($enrollment->visualAutomation->client_id, fn (): int => $this->processEnrollment($enrollment));
        }

        return $processed;
    }

    /**
     * Get IDs of enrollments that have steps ready to process.
     *
     * @return LazyCollection<int, int>
     */
    public function findProcessableEnrollmentIds(): LazyCollection
    {
        return $this->processableEnrollmentsQuery()->pluck('id')->lazy();
    }

    /**
     * The enrollments of every client. The cron reads them with no tenant,
     * and each enrollment is then processed as the client of its automation.
     *
     * @return Builder<VisualAutomationEnrollment>
     */
    private function processableEnrollmentsQuery(): Builder
    {
        return VisualAutomationEnrollment::query()
            ->where('status', 'active')
            ->whereHas('visualAutomation', fn ($q) => $q->withoutGlobalScopes()->where('status', VisualAutomation::STATUS_LIVE))
            ->whereHas('steps', fn ($q) => $q
                ->where('status', VisualAutomationContactStep::STATUS_PENDING)
                ->orWhere(fn ($w) => $w
                    ->where('status', VisualAutomationContactStep::STATUS_WAITING)
                    ->where('wait_until', '<=', now())
                )
                ->orWhere(fn ($w) => $this->dueSequenceWaits($w))
            );
    }

    /**
     * The steps that wait for a sequence and are due for a poll. They have
     * no wait_until. After each poll, next_check_at moves one interval ahead.
     *
     * @param  Builder<VisualAutomationContactStep>  $query
     * @return Builder<VisualAutomationContactStep>
     */
    private function dueSequenceWaits(Builder $query): Builder
    {
        return $query
            ->where('status', VisualAutomationContactStep::STATUS_WAITING)
            ->whereNull('wait_until')
            ->where(fn ($w) => $w->whereNull('next_check_at')->orWhere('next_check_at', '<=', now()));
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

        if (! $automation || ! $contact) {
            return 0;
        }

        if ($contact->unsubscribed_at) {
            $this->cancelEnrollment($enrollment);

            return 0;
        }

        return $this->resumeFinishedDelays($enrollment, $automation)
            + $this->pollSequenceWaits($enrollment, $automation, $contact)
            + $this->processPendingSteps($enrollment, $contact);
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
            $this->completeAndAdvance($step, $enrollment, $automation);
        }

        return $readyDelays->count();
    }

    /**
     * Phase 2: the safety net for a missed `ContactSequenceFinished` event.
     * Advance each due add_sequence step whose sequence is finished. Poll a
     * step that still waits again after SEQUENCE_RECHECK_MINUTES.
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
            } elseif ($value !== null && $this->shouldAdvancePastSequence($contact, (int) $value)) {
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
    private function processPendingSteps(VisualAutomationEnrollment $enrollment, Contact $contact): int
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
                if ($contact->unsubscribed_at) {
                    $this->cancelEnrollment($enrollment);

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
        return now()->addMinutes(self::SEQUENCE_RECHECK_MINUTES);
    }

    /**
     * Process a single step.
     */
    public function processStep(VisualAutomationContactStep $step, ?VisualAutomationEnrollment $enrollment = null): void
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

            $step->update([
                'status' => VisualAutomationContactStep::STATUS_COMPLETED,
                'processed_at' => now(),
            ]);

            $this->cancelEnrollment($enrollment);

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
        Log::warning('A visual automation action skipped a missing target.', [
            'visual_automation_id' => $automation->id,
            'enrollment_id' => $enrollment->id,
            'node_id' => $node['id'],
            'action_type' => $node['data']['action_type'] ?? null,
            'value' => $node['data']['value'] ?? null,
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
                ->whereHas('visualAutomation'))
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

    private function processDelayNode(
        VisualAutomationContactStep $step,
        array $node,
    ): void {
        $data = $node['data'] ?? [];
        $duration = (int) ($data['duration'] ?? 1);
        $unit = $data['unit'] ?? 'days';

        $waitUntil = match ($unit) {
            'minutes' => now()->addMinutes($duration),
            'hours' => now()->addHours($duration),
            'days' => now()->addDays($duration),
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

        $result = $this->evaluateCondition($contact, $conditionType, $value);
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
            ->whereIn('status', [
                VisualAutomationContactStep::STATUS_PENDING,
                VisualAutomationContactStep::STATUS_WAITING,
            ])
            ->exists();

        if (! $hasActiveSteps) {
            $enrollment->update([
                'status' => 'completed',
                'completed_at' => now(),
            ]);
        }
    }

    /**
     * Cancel all remaining steps and complete the enrollment.
     */
    private function cancelEnrollment(VisualAutomationEnrollment $enrollment): void
    {
        $enrollment->steps()
            ->whereIn('status', [
                VisualAutomationContactStep::STATUS_PENDING,
                VisualAutomationContactStep::STATUS_WAITING,
            ])
            ->update([
                'status' => VisualAutomationContactStep::STATUS_SKIPPED,
                'processed_at' => now(),
            ]);

        $enrollment->update([
            'status' => 'completed',
            'completed_at' => now(),
        ]);
    }
}

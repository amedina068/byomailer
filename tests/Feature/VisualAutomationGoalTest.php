<?php

namespace Tests\Feature;

use App\Enums\EnrollmentExitReason;
use App\Jobs\ProcessVisualAutomationEnrollmentJob;
use App\Models\Contact;
use App\Models\MailList;
use App\Models\Sequence;
use App\Models\Tag;
use App\Models\Topic;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Models\VisualAutomationContactStep;
use App\Models\VisualAutomationEnrollment;
use App\Services\VisualAutomationEngine;
use App\Support\Tenant;
use App\Support\VisualAutomationReentry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The engine side of the goals and the exit conditions of a visual
 * automation.
 */
class VisualAutomationGoalTest extends TestCase
{
    use RefreshDatabase;

    private VisualAutomationEngine $engine;

    private User $user;

    private Contact $contact;

    private Tag $nextTag;

    protected function setUp(): void
    {
        parent::setUp();

        $this->engine = app(VisualAutomationEngine::class);
        $this->user = User::factory()->create();
        $this->actingAsTenant($this->user->client_id);
        $this->contact = Contact::factory()->for($this->user)->create();
        $this->nextTag = Tag::factory()->for($this->user)->create();
    }

    /**
     * A live automation: trigger, then the first action (optional), then a
     * one-day delay, then an action that adds the next tag.
     *
     * @param  array<string, mixed>  $rules
     * @param  array<string, mixed>|null  $firstAction
     */
    private function automation(array $rules = [], ?array $firstAction = null, string $reentry = VisualAutomationReentry::NEVER): VisualAutomation
    {
        $node = fn (string $id, string $type, array $data): array => ['id' => $id, 'type' => $type, 'position' => ['x' => 0, 'y' => 0], 'data' => $data];
        $nodes = [$node('trigger-1', 'trigger', ['trigger_type' => 'api'])];
        $edges = [];
        $previous = 'trigger-1';

        if ($firstAction !== null) {
            $nodes[] = $node('first-1', 'action', $firstAction);
            $edges[] = ['id' => 'e-first', 'source' => 'trigger-1', 'target' => 'first-1'];
            $previous = 'first-1';
        }

        $nodes[] = $node('delay-1', 'delay', ['duration' => 1, 'unit' => 'days']);
        $nodes[] = $node('action-1', 'action', ['action_type' => 'add_tag', 'value' => $this->nextTag->id]);
        $edges[] = ['id' => 'e1', 'source' => $previous, 'target' => 'delay-1'];
        $edges[] = ['id' => 'e2', 'source' => 'delay-1', 'target' => 'action-1'];

        return VisualAutomation::factory()->for($this->user)->live()->create([
            'workflow' => ['nodes' => $nodes, 'edges' => $edges, ...$rules],
            'reentry' => $reentry,
        ]);
    }

    /**
     * Enroll the contact and run the first pass, so the contact waits in the delay.
     */
    private function parkInDelay(VisualAutomation $automation): VisualAutomationEnrollment
    {
        $enrollment = $this->engine->enroll($automation, $this->contact);
        $this->engine->processAllPending();

        $this->assertSame(VisualAutomationContactStep::STATUS_WAITING, $this->stepStatus($enrollment, 'delay-1'));

        return $enrollment;
    }

    private function stepStatus(VisualAutomationEnrollment $enrollment, string $nodeId): ?string
    {
        return $enrollment->steps()->where('node_id', $nodeId)->value('status');
    }

    private function assertEndedWith(VisualAutomationEnrollment $enrollment, ?EnrollmentExitReason $reason): void
    {
        $enrollment = $enrollment->fresh();

        $this->assertSame('completed', $enrollment->status);
        $this->assertNotNull($enrollment->completed_at);
        $this->assertNull($enrollment->active_contact_id);
        $this->assertSame($reason, $enrollment->exit_reason);
    }

    public function test_a_contact_in_a_delay_that_meets_a_goal_leaves_as_converted(): void
    {
        $goalTag = Tag::factory()->for($this->user)->create();
        $enrollment = $this->parkInDelay($this->automation(['goals' => [['type' => 'has_tag', 'value' => $goalTag->id]]]));

        $this->contact->tags()->attach($goalTag);
        $this->engine->processAllPending();

        $this->assertEndedWith($enrollment, EnrollmentExitReason::Goal);
        $this->assertSame(VisualAutomationContactStep::STATUS_SKIPPED, $this->stepStatus($enrollment, 'delay-1'));
        $this->assertNull($this->stepStatus($enrollment, 'action-1'));
        $this->assertFalse($this->contact->tags()->whereKey($this->nextTag->id)->exists());
    }

    public function test_a_contact_that_meets_an_exit_condition_leaves_with_that_reason(): void
    {
        $list = MailList::factory()->for($this->user)->create();
        $enrollment = $this->parkInDelay($this->automation(['exit_conditions' => [['type' => 'in_list', 'value' => $list->id]]]));

        $this->contact->lists()->attach($list);
        $this->engine->processAllPending();

        $this->assertEndedWith($enrollment, EnrollmentExitReason::ExitCondition);
    }

    public function test_a_goal_wins_over_an_exit_condition(): void
    {
        $goalTag = Tag::factory()->for($this->user)->create();
        $exitTag = Tag::factory()->for($this->user)->create();
        $enrollment = $this->parkInDelay($this->automation([
            'goals' => [['type' => 'has_tag', 'value' => $goalTag->id]],
            'exit_conditions' => [['type' => 'has_tag', 'value' => $exitTag->id]],
        ]));

        $this->contact->tags()->attach([$goalTag->id, $exitTag->id]);
        $this->engine->processAllPending();

        $this->assertEndedWith($enrollment, EnrollmentExitReason::Goal);
    }

    public function test_a_topic_rule_reads_only_a_subscribed_topic(): void
    {
        $topic = Topic::factory()->for($this->user)->create(['client_id' => $this->user->client_id]);
        $enrollment = $this->parkInDelay($this->automation(['exit_conditions' => [['type' => 'subscribed_to_topic', 'value' => $topic->id]]]));

        $this->contact->topics()->attach($topic, ['subscribed_at' => now(), 'unsubscribed_at' => now()]);
        $this->engine->processAllPending();

        $this->assertSame('active', $enrollment->fresh()->status);

        $this->contact->topics()->updateExistingPivot($topic->id, ['unsubscribed_at' => null]);
        $this->engine->processAllPending();

        $this->assertEndedWith($enrollment, EnrollmentExitReason::ExitCondition);
    }

    public function test_a_contact_that_waits_for_a_sequence_leaves_at_a_sequence_goal(): void
    {
        $waitSequence = Sequence::factory()->for($this->user)->create();
        $goalSequence = Sequence::factory()->for($this->user)->create();
        $automation = $this->automation(
            ['goals' => [['type' => 'in_sequence', 'value' => $goalSequence->id]]],
            ['action_type' => 'add_sequence', 'value' => $waitSequence->id],
        );
        $enrollment = $this->engine->enroll($automation, $this->contact);
        $enrollment->steps()->where('node_id', 'first-1')->update([
            'status' => VisualAutomationContactStep::STATUS_WAITING,
            'next_check_at' => now()->addHour(),
        ]);

        $this->contact->sequences()->attach($goalSequence);
        $this->engine->processAllPending();

        $this->assertEndedWith($enrollment, EnrollmentExitReason::Goal);
        $this->assertSame(VisualAutomationContactStep::STATUS_SKIPPED, $this->stepStatus($enrollment, 'first-1'));
    }

    public function test_an_action_that_reaches_the_goal_stops_the_next_step(): void
    {
        $goalTag = Tag::factory()->for($this->user)->create();
        $automation = $this->automation(
            ['goals' => [['type' => 'has_tag', 'value' => $goalTag->id]]],
            ['action_type' => 'add_tag', 'value' => $goalTag->id],
        );

        $enrollment = $this->engine->enroll($automation, $this->contact);
        $this->engine->processAllPending();

        $this->assertEndedWith($enrollment, EnrollmentExitReason::Goal);
        $this->assertSame(VisualAutomationContactStep::STATUS_COMPLETED, $this->stepStatus($enrollment, 'first-1'));
        $this->assertSame(VisualAutomationContactStep::STATUS_SKIPPED, $this->stepStatus($enrollment, 'delay-1'));
    }

    public function test_a_contact_that_already_meets_a_goal_leaves_before_the_first_step(): void
    {
        $goalTag = Tag::factory()->for($this->user)->create();
        $this->contact->tags()->attach($goalTag);
        $automation = $this->automation(
            ['goals' => [['type' => 'has_tag', 'value' => $goalTag->id]]],
            ['action_type' => 'add_tag', 'value' => $this->nextTag->id],
        );

        $enrollment = $this->engine->enroll($automation, $this->contact);
        $this->engine->processAllPending();

        $this->assertEndedWith($enrollment, EnrollmentExitReason::Goal);
        $this->assertSame(VisualAutomationContactStep::STATUS_SKIPPED, $this->stepStatus($enrollment, 'first-1'));
        $this->assertFalse($this->contact->tags()->whereKey($this->nextTag->id)->exists());
    }

    public function test_a_rule_with_a_deleted_record_or_an_unknown_type_never_matches(): void
    {
        $deletedTag = Tag::factory()->for($this->user)->create();
        $enrollment = $this->parkInDelay($this->automation([
            'goals' => [['type' => 'has_tag', 'value' => $deletedTag->id], ['type' => 'not_has_tag', 'value' => $this->nextTag->id]],
            'exit_conditions' => [['type' => 'in_list', 'value' => null]],
        ]));
        $deletedTag->delete();

        $this->engine->processAllPending();

        $this->assertSame('active', $enrollment->fresh()->status);
        $this->assertSame([], $this->engine->findProcessableEnrollmentIds()->all());
    }

    public function test_an_enrollment_ends_only_once(): void
    {
        $goalTag = Tag::factory()->for($this->user)->create();
        $exitTag = Tag::factory()->for($this->user)->create();
        $enrollment = $this->parkInDelay($this->automation([
            'goals' => [['type' => 'has_tag', 'value' => $goalTag->id]],
            'exit_conditions' => [['type' => 'has_tag', 'value' => $exitTag->id]],
        ]));
        $stale = VisualAutomationEnrollment::query()->with(['visualAutomation', 'contact'])->find($enrollment->id);

        $this->contact->tags()->attach($goalTag);
        $this->engine->processAllPending();
        $endedAt = $enrollment->fresh()->completed_at;

        // A second worker read the enrollment before the first one ended it.
        $this->travel(5)->minutes();
        $this->contact->tags()->detach($goalTag);
        $this->contact->tags()->attach($exitTag);
        $this->assertSame(0, $this->engine->processEnrollment($stale));

        $this->assertEndedWith($enrollment, EnrollmentExitReason::Goal);
        $this->assertEquals($endedAt, $enrollment->fresh()->completed_at);
    }

    public function test_a_stale_processing_step_is_released_and_skipped_when_the_contact_meets_a_goal(): void
    {
        $goalTag = Tag::factory()->for($this->user)->create();
        $enrollment = $this->parkInDelay($this->automation(['goals' => [['type' => 'has_tag', 'value' => $goalTag->id]]]));
        VisualAutomationContactStep::query()
            ->where('enrollment_id', $enrollment->id)
            ->where('node_id', 'delay-1')
            ->toBase()
            ->update(['status' => VisualAutomationContactStep::STATUS_PROCESSING, 'updated_at' => now()->subHour()]);

        $this->contact->tags()->attach($goalTag);
        $this->engine->processAllPending();

        $this->assertEndedWith($enrollment, EnrollmentExitReason::Goal);
        $this->assertSame(VisualAutomationContactStep::STATUS_SKIPPED, $this->stepStatus($enrollment, 'delay-1'));
    }

    public function test_re_entry_rules_apply_after_a_goal_exit(): void
    {
        $goalTag = Tag::factory()->for($this->user)->create();
        $rules = ['goals' => [['type' => 'has_tag', 'value' => $goalTag->id]]];
        $never = $this->automation($rules);
        $again = $this->automation($rules, null, VisualAutomationReentry::AFTER_EXIT);
        $this->parkInDelay($never);
        $this->parkInDelay($again);

        $this->contact->tags()->attach($goalTag);
        $this->engine->processAllPending();
        $this->contact->tags()->detach($goalTag);

        $this->assertNull($this->engine->enroll($never, $this->contact));
        $this->assertSame('active', $this->engine->enroll($again, $this->contact)?->status);
    }

    public function test_the_cron_dispatches_a_parked_enrollment_that_meets_a_rule_with_no_tenant(): void
    {
        Queue::fake();
        $goalTag = Tag::factory()->for($this->user)->create();
        $withRule = $this->parkInDelay($this->automation(['goals' => [['type' => 'has_tag', 'value' => $goalTag->id]]]));
        $paused = $this->automation(['goals' => [['type' => 'has_tag', 'value' => $goalTag->id]]]);
        $this->parkInDelay($paused);
        $paused->update(['status' => VisualAutomation::STATUS_DRAFT]);
        $this->parkInDelay($this->automation());
        $this->contact->tags()->attach($goalTag);
        Context::forgetHidden(Tenant::CONTEXT_KEY);

        $this->artisan('visual-automations:process')->assertSuccessful();

        Queue::assertPushed(ProcessVisualAutomationEnrollmentJob::class, 1);
        Queue::assertPushed(ProcessVisualAutomationEnrollmentJob::class, fn ($job): bool => $job->enrollmentId === $withRule->id);

        (new ProcessVisualAutomationEnrollmentJob($withRule->id))->handle($this->engine);

        $this->assertEndedWith($withRule, EnrollmentExitReason::Goal);
    }

    public function test_an_automation_without_rules_is_not_changed(): void
    {
        $enrollment = $this->parkInDelay($this->automation());

        $this->travel(2)->days();
        $this->engine->processAllPending();

        $this->assertEndedWith($enrollment, null);
        $this->assertTrue($this->contact->tags()->whereKey($this->nextTag->id)->exists());
    }
}

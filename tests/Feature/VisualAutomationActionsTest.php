<?php

namespace Tests\Feature;

use App\Events\ContactAttributesChanged;
use App\Jobs\SendVisualAutomationWebhookJob;
use App\Models\Automation;
use App\Models\Contact;
use App\Models\ContactMail;
use App\Models\Sequence;
use App\Models\SequenceStep;
use App\Models\Tag;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Models\VisualAutomationContactStep;
use App\Models\VisualAutomationEnrollment;
use App\Services\SequenceStepScheduler;
use App\Services\VisualAutomationEngine;
use App\Support\VisualAutomationReentry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The engine runs the webhook, set_attribute, remove_from_sequence,
 * exit_automation and start_automation actions.
 */
class VisualAutomationActionsTest extends TestCase
{
    use RefreshDatabase;

    private VisualAutomationEngine $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->engine = app(VisualAutomationEngine::class);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function node(string $id, string $type, array $data = []): array
    {
        return ['id' => $id, 'type' => $type, 'position' => ['x' => 0, 'y' => 0], 'data' => $data];
    }

    /**
     * An automation: the trigger, then each action in a line.
     *
     * @param  list<array<string, mixed>>  $actions
     */
    private function flow(User $user, array $actions, string $status = VisualAutomation::STATUS_LIVE): VisualAutomation
    {
        $nodes = [self::node('trigger-1', 'trigger', ['trigger_type' => 'tag_added'])];
        $edges = [];
        $previous = 'trigger-1';

        foreach ($actions as $index => $data) {
            $id = 'action-'.($index + 1);
            $nodes[] = self::node($id, 'action', $data);
            $edges[] = ['id' => "edge-{$id}", 'source' => $previous, 'target' => $id];
            $previous = $id;
        }

        return VisualAutomation::factory()->for($user)->create([
            'status' => $status,
            'workflow' => ['nodes' => $nodes, 'edges' => $edges],
        ]);
    }

    private function completedAt(Contact $contact, Sequence $sequence): ?string
    {
        return DB::table('contact_sequence')
            ->where('contact_id', $contact->id)
            ->where('sequence_id', $sequence->id)
            ->value('completed_at');
    }

    private function stepStatus(VisualAutomationEnrollment $enrollment, string $nodeId): ?string
    {
        return $enrollment->steps()->where('node_id', $nodeId)->value('status');
    }

    // set_attribute

    public function test_set_attribute_sets_the_attribute_and_keeps_the_others(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $contact = Contact::factory()->for($user)->create(['extra_attributes' => ['city' => 'Lima', 'plan' => 'free']]);
        $automation = $this->flow($user, [['action_type' => 'set_attribute', 'attribute_key' => 'plan', 'attribute_value' => 'pro']]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending();

        $this->assertSame(['city' => 'Lima', 'plan' => 'pro'], $contact->refresh()->extra_attributes);
        $this->assertSame('completed', $this->stepStatus($enrollment, 'action-1'));
        $this->assertSame('completed', $enrollment->refresh()->status);
    }

    public function test_set_attribute_fires_the_attribute_changed_event(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        Automation::factory()->for($user)->create([
            'is_live' => true,
            'type' => Automation::TYPE_SIMPLE,
            'condition' => ['type' => 'attribute_changed', 'value' => 'plan'],
            'actions' => [],
        ]);
        $contact = Contact::factory()->for($user)->create(['extra_attributes' => ['plan' => 'free']]);
        $automation = $this->flow($user, [['action_type' => 'set_attribute', 'attribute_key' => 'plan', 'attribute_value' => 'pro']]);
        $this->engine->enroll($automation, $contact);

        Event::fake([ContactAttributesChanged::class]);
        $this->engine->processAllPending();

        Event::assertDispatched(
            ContactAttributesChanged::class,
            fn (ContactAttributesChanged $event): bool => $event->contact->is($contact)
                && $event->changes === ['plan' => ['old' => 'free', 'new' => 'pro']],
        );
    }

    public function test_set_attribute_with_no_key_is_skipped_and_the_flow_continues(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $contact = Contact::factory()->for($user)->create(['extra_attributes' => ['plan' => 'free']]);
        $tag = Tag::factory()->for($user)->create();
        $automation = $this->flow($user, [
            ['action_type' => 'set_attribute', 'attribute_key' => ' ', 'attribute_value' => 'pro'],
            ['action_type' => 'add_tag', 'value' => $tag->id],
        ]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending();

        $this->assertSame(['plan' => 'free'], $contact->refresh()->extra_attributes);
        $this->assertSame('skipped', $this->stepStatus($enrollment, 'action-1'));
        $this->assertTrue($contact->tags()->whereKey($tag->id)->exists());
    }

    // remove_from_sequence

    public function test_remove_from_sequence_ends_the_sequence_and_skips_its_pending_mails(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $contact = Contact::factory()->for($user)->create();
        $sequence = Sequence::factory()->for($user)->create();
        $sequenceStep = SequenceStep::factory()->for($sequence)->create();
        $contact->sequences()->attach($sequence);
        $mail = ContactMail::factory()->for($contact)->forSequenceStep($sequenceStep)->create([
            'status' => 'pending',
            'sent_at' => null,
        ]);
        $automation = $this->flow($user, [['action_type' => 'remove_from_sequence', 'value' => $sequence->id]]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending();

        $this->assertNotNull($this->completedAt($contact, $sequence));
        $this->assertSame('skipped', $mail->refresh()->status);
        $this->assertSame(SequenceStepScheduler::AUTOMATION_EXIT_REASON, $mail->failure_reason);
        $this->assertSame('completed', $this->stepStatus($enrollment, 'action-1'));
    }

    public function test_remove_from_sequence_completes_when_the_contact_is_not_in_the_sequence(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $contact = Contact::factory()->for($user)->create();
        $sequence = Sequence::factory()->for($user)->create();
        $automation = $this->flow($user, [['action_type' => 'remove_from_sequence', 'value' => $sequence->id]]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending();

        $this->assertFalse($contact->sequences()->whereKey($sequence->id)->exists());
        $this->assertSame('completed', $this->stepStatus($enrollment, 'action-1'));
    }

    public function test_remove_from_sequence_skips_a_deleted_sequence_and_continues(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $contact = Contact::factory()->for($user)->create();
        $tag = Tag::factory()->for($user)->create();
        $sequence = Sequence::factory()->for($user)->create();
        $automation = $this->flow($user, [
            ['action_type' => 'remove_from_sequence', 'value' => $sequence->id],
            ['action_type' => 'add_tag', 'value' => $tag->id],
        ]);
        $enrollment = $this->engine->enroll($automation, $contact);
        $sequence->delete();

        $this->engine->processAllPending();

        $this->assertSame('skipped', $this->stepStatus($enrollment, 'action-1'));
        $this->assertTrue($contact->tags()->whereKey($tag->id)->exists());
    }

    public function test_remove_from_sequence_does_not_touch_a_sequence_of_another_client(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $contact = Contact::factory()->for($user)->create();
        $otherSequence = Sequence::factory()->for($otherUser)->create();
        $contact->sequences()->attach($otherSequence);
        $automation = $this->flow($user, [['action_type' => 'remove_from_sequence', 'value' => $otherSequence->id]]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending();

        $this->assertTrue(DB::table('contact_sequence')->where('contact_id', $contact->id)->where('sequence_id', $otherSequence->id)->exists());
        $this->assertNull($this->completedAt($contact, $otherSequence));
        $this->assertSame('skipped', $this->stepStatus($enrollment, 'action-1'));
    }

    // exit_automation

    public function test_exit_automation_ends_the_enrollment_at_once(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $contact = Contact::factory()->for($user)->create();
        $tag = Tag::factory()->for($user)->create();
        $automation = $this->flow($user, [
            ['action_type' => 'exit_automation'],
            ['action_type' => 'add_tag', 'value' => $tag->id],
        ]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending();

        $enrollment->refresh();
        $this->assertSame('completed', $enrollment->status);
        $this->assertNotNull($enrollment->completed_at);
        $this->assertSame('completed', $this->stepStatus($enrollment, 'action-1'));
        $this->assertNull($this->stepStatus($enrollment, 'action-2'));
        $this->assertFalse($contact->tags()->whereKey($tag->id)->exists());
        $this->assertNull($contact->refresh()->unsubscribed_at);
    }

    public function test_exit_automation_skips_the_open_steps_of_other_branches(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $contact = Contact::factory()->for($user)->create();
        $automation = $this->flow($user, [['action_type' => 'exit_automation']]);
        $enrollment = $this->engine->enroll($automation, $contact);
        $waiting = $enrollment->steps()->create([
            'node_id' => 'delay-elsewhere',
            'status' => VisualAutomationContactStep::STATUS_WAITING,
            'wait_until' => now()->addDay(),
        ]);

        $this->engine->processAllPending();

        $this->assertSame(VisualAutomationContactStep::STATUS_SKIPPED, $waiting->refresh()->status);
        $this->assertSame('completed', $enrollment->refresh()->status);
    }

    // start_automation

    public function test_start_automation_enrolls_the_contact_in_the_target(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $contact = Contact::factory()->for($user)->create();
        $tag = Tag::factory()->for($user)->create();
        $target = $this->flow($user, [['action_type' => 'add_tag', 'value' => $tag->id]]);
        $automation = $this->flow($user, [['action_type' => 'start_automation', 'value' => $target->id]]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending();
        $this->engine->processAllPending();

        $this->assertSame('completed', $this->stepStatus($enrollment, 'action-1'));
        $this->assertSame('completed', $enrollment->refresh()->status);
        $this->assertTrue($target->enrollments()->where('contact_id', $contact->id)->exists());
        $this->assertTrue($contact->tags()->whereKey($tag->id)->exists());
    }

    /**
     * A target with several entry points starts at the steps of its first
     * trigger, in node order.
     */
    public function test_start_automation_enrolls_through_the_first_trigger_of_the_target(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $contact = Contact::factory()->for($user)->create();
        $first = Tag::factory()->for($user)->create();
        $second = Tag::factory()->for($user)->create();
        $target = VisualAutomation::factory()->for($user)->create([
            'status' => VisualAutomation::STATUS_LIVE,
            'workflow' => [
                'nodes' => [
                    self::node('trigger-api', 'trigger', ['trigger_type' => 'api']),
                    self::node('action-first', 'action', ['action_type' => 'add_tag', 'value' => $first->id]),
                    self::node('trigger-tag', 'trigger', ['trigger_type' => 'tag_added']),
                    self::node('action-second', 'action', ['action_type' => 'add_tag', 'value' => $second->id]),
                ],
                'edges' => [
                    ['id' => 'edge-1', 'source' => 'trigger-api', 'target' => 'action-first'],
                    ['id' => 'edge-2', 'source' => 'trigger-tag', 'target' => 'action-second'],
                ],
            ],
        ]);
        $automation = $this->flow($user, [['action_type' => 'start_automation', 'value' => $target->id]]);

        $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending();
        $this->engine->processAllPending();

        $targetEnrollment = $target->enrollments()->sole();
        $this->assertSame(['action-first'], $targetEnrollment->steps()->pluck('node_id')->all());
        $this->assertTrue($contact->tags()->whereKey($first->id)->exists());
        $this->assertFalse($contact->tags()->whereKey($second->id)->exists());
    }

    public function test_start_automation_follows_the_re_entry_setting_of_the_target(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $contact = Contact::factory()->for($user)->create();
        $target = $this->flow($user, []);
        $this->engine->enroll($target, $contact);
        $this->travel(VisualAutomationEngine::START_AUTOMATION_GUARD_MINUTES + 1)->minutes();
        $automation = $this->flow($user, [['action_type' => 'start_automation', 'value' => $target->id]]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending();

        $this->assertSame('completed', $this->stepStatus($enrollment, 'action-1'));
        $this->assertSame(1, $target->enrollments()->count());
    }

    public function test_start_automation_skips_a_draft_target_with_a_warning(): void
    {
        Log::spy();
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $contact = Contact::factory()->for($user)->create();
        $tag = Tag::factory()->for($user)->create();
        $target = $this->flow($user, [['action_type' => 'add_tag', 'value' => $tag->id]], VisualAutomation::STATUS_DRAFT);
        $automation = $this->flow($user, [
            ['action_type' => 'start_automation', 'value' => $target->id],
            ['action_type' => 'add_tag', 'value' => $tag->id],
        ]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending();

        $this->assertSame('skipped', $this->stepStatus($enrollment, 'action-1'));
        $this->assertSame('completed', $this->stepStatus($enrollment, 'action-2'));
        $this->assertFalse($target->enrollments()->exists());
        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $message, array $context): bool => str_contains($message, 'not live')
                && $context['target_visual_automation_id'] === $target->id,
        );
    }

    public function test_start_automation_skips_a_deleted_target(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $contact = Contact::factory()->for($user)->create();
        $target = $this->flow($user, []);
        $automation = $this->flow($user, [['action_type' => 'start_automation', 'value' => $target->id]]);
        $enrollment = $this->engine->enroll($automation, $contact);
        $target->delete();

        $this->engine->processAllPending();

        $this->assertSame('skipped', $this->stepStatus($enrollment, 'action-1'));
        $this->assertSame('completed', $enrollment->refresh()->status);
    }

    public function test_start_automation_never_enrolls_in_an_automation_of_another_client(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $contact = Contact::factory()->for($user)->create();
        $foreign = $this->flow($otherUser, []);
        $automation = $this->flow($user, [['action_type' => 'start_automation', 'value' => $foreign->id]]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending();

        $this->assertSame('skipped', $this->stepStatus($enrollment, 'action-1'));
        $this->assertFalse(VisualAutomationEnrollment::query()->where('visual_automation_id', $foreign->id)->exists());
    }

    public function test_start_automation_skips_its_own_automation(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $contact = Contact::factory()->for($user)->create();
        $automation = $this->flow($user, []);
        $automation->update(['workflow' => [
            'nodes' => [
                self::node('trigger-1', 'trigger', ['trigger_type' => 'tag_added']),
                self::node('action-1', 'action', ['action_type' => 'start_automation', 'value' => $automation->id]),
            ],
            'edges' => [['id' => 'edge-1', 'source' => 'trigger-1', 'target' => 'action-1']],
        ]]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending();

        $this->assertSame('skipped', $this->stepStatus($enrollment, 'action-1'));
        $this->assertSame(1, $automation->enrollments()->count());
    }

    public function test_two_automations_that_start_each_other_do_not_loop(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $contact = Contact::factory()->for($user)->create();
        $first = $this->flow($user, []);
        $second = $this->flow($user, [['action_type' => 'start_automation', 'value' => $first->id]]);
        $first->update(['workflow' => [
            'nodes' => [
                self::node('trigger-1', 'trigger', ['trigger_type' => 'tag_added']),
                self::node('action-1', 'action', ['action_type' => 'start_automation', 'value' => $second->id]),
            ],
            'edges' => [['id' => 'edge-1', 'source' => 'trigger-1', 'target' => 'action-1']],
        ]]);

        $this->engine->enroll($first, $contact);

        for ($run = 0; $run < 5; $run++) {
            $this->engine->processAllPending();
        }

        $this->assertSame(1, $first->enrollments()->count());
        $this->assertSame(1, $second->enrollments()->count());
        $this->assertSame(0, VisualAutomationEnrollment::query()->where('status', 'active')->count());
        $this->assertSame(0, VisualAutomationContactStep::query()->where('status', 'pending')->count());
    }

    /**
     * Re-entry `after_exit` with no wait lets a contact enter an automation
     * again at once. The loop guard of start_automation still ends the loop.
     */
    public function test_two_automations_that_start_each_other_with_reentry_stop_after_a_bounded_number_of_runs(): void
    {
        Log::spy();
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $contact = Contact::factory()->for($user)->create();
        $reentry = ['reentry' => VisualAutomationReentry::AFTER_EXIT, 'reentry_wait_days' => 0];
        $first = $this->flow($user, []);
        $second = $this->flow($user, [['action_type' => 'start_automation', 'value' => $first->id]]);
        $second->update($reentry);
        $first->update([...$reentry, 'workflow' => [
            'nodes' => [
                self::node('trigger-1', 'trigger', ['trigger_type' => 'tag_added']),
                self::node('action-1', 'action', ['action_type' => 'start_automation', 'value' => $second->id]),
            ],
            'edges' => [['id' => 'edge-1', 'source' => 'trigger-1', 'target' => 'action-1']],
        ]]);

        $this->engine->enroll($first, $contact);

        for ($run = 0; $run < 10; $run++) {
            $this->engine->processAllPending();
        }

        $this->assertSame(1, $first->enrollments()->count());
        $this->assertSame(1, $second->enrollments()->count());
        $this->assertSame(0, VisualAutomationEnrollment::query()->where('status', 'active')->count());
        $this->assertSame(0, VisualAutomationContactStep::query()->where('status', 'pending')->count());
        $secondEnrollment = $second->enrollments()->sole();
        $this->assertSame('skipped', $this->stepStatus($secondEnrollment, 'action-1'));
        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $message, array $context): bool => str_contains($message, 'in the last')
                && $context['target_visual_automation_id'] === $first->id,
        );
    }

    public function test_start_automation_enrolls_again_after_the_loop_guard_window(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $contact = Contact::factory()->for($user)->create();
        $target = $this->flow($user, []);
        $target->update(['reentry' => VisualAutomationReentry::AFTER_EXIT, 'reentry_wait_days' => 0]);
        $this->engine->enroll($target, $contact);
        $automation = $this->flow($user, [['action_type' => 'start_automation', 'value' => $target->id]]);

        $this->travel(VisualAutomationEngine::START_AUTOMATION_GUARD_MINUTES + 1)->minutes();
        $enrollment = $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending();

        $this->assertSame('completed', $this->stepStatus($enrollment, 'action-1'));
        $this->assertSame(2, $target->enrollments()->count());
    }

    // webhook

    public function test_webhook_queues_a_delivery_and_continues_the_flow(): void
    {
        Queue::fake([SendVisualAutomationWebhookJob::class]);
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $contact = Contact::factory()->for($user)->create(['name' => 'Ada', 'extra_attributes' => ['plan' => 'pro']]);
        $tag = Tag::factory()->for($user)->create();
        $automation = $this->flow($user, [
            ['action_type' => 'webhook', 'url' => 'https://hooks.example.com/in'],
            ['action_type' => 'add_tag', 'value' => $tag->id],
        ]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending();

        $this->assertSame('completed', $this->stepStatus($enrollment, 'action-1'));
        $this->assertTrue($contact->tags()->whereKey($tag->id)->exists());
        Queue::assertPushedOn('webhooks', SendVisualAutomationWebhookJob::class);
        Queue::assertPushed(SendVisualAutomationWebhookJob::class, function (SendVisualAutomationWebhookJob $job) use ($automation, $contact): bool {
            return $job->url === 'https://hooks.example.com/in'
                && $job->visualAutomationId === $automation->id
                && $job->payload['event'] === SendVisualAutomationWebhookJob::EVENT
                && $job->payload['automation'] === ['id' => $automation->id, 'name' => $automation->name]
                && $job->payload['node_id'] === 'action-1'
                && $job->payload['contact'] === [
                    'id' => $contact->id,
                    'uuid' => $contact->uuid,
                    'email' => $contact->email,
                    'name' => 'Ada',
                    'attributes' => ['plan' => 'pro'],
                ]
                && is_string($job->payload['occurred_at']);
        });
    }

    public function test_webhook_with_no_url_is_skipped_and_the_flow_continues(): void
    {
        Queue::fake([SendVisualAutomationWebhookJob::class]);
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $contact = Contact::factory()->for($user)->create();
        $tag = Tag::factory()->for($user)->create();
        $automation = $this->flow($user, [
            ['action_type' => 'webhook'],
            ['action_type' => 'add_tag', 'value' => $tag->id],
        ]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending();

        $this->assertSame('skipped', $this->stepStatus($enrollment, 'action-1'));
        $this->assertTrue($contact->tags()->whereKey($tag->id)->exists());
        Queue::assertNothingPushed();
    }
}

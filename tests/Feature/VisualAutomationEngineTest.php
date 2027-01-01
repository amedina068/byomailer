<?php

namespace Tests\Feature;

use App\Events\ContactSequenceFinished;
use App\Events\ContactTagsSynced;
use App\Jobs\ProcessVisualAutomationEnrollmentJob;
use App\Listeners\AdvanceVisualAutomationOnSequenceFinished;
use App\Models\Contact;
use App\Models\ContactMail;
use App\Models\MailList;
use App\Models\Sequence;
use App\Models\SequenceStep;
use App\Models\Tag;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Models\VisualAutomationEnrollment;
use App\Services\SequenceStepScheduler;
use App\Services\VisualAutomationEngine;
use App\Support\Tenant;
use Carbon\Carbon;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class VisualAutomationEngineTest extends TestCase
{
    use RefreshDatabase;

    private VisualAutomationEngine $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->engine = app(VisualAutomationEngine::class);
    }

    private function createAutomationWithWorkflow(User $user, array $nodes, array $edges): VisualAutomation
    {
        return VisualAutomation::factory()->for($user)->live()->create([
            'workflow' => ['nodes' => $nodes, 'edges' => $edges],
        ]);
    }

    public function test_enroll_creates_enrollment_and_first_step(): void
    {
        $user = User::factory()->create();
        $contact = Contact::factory()->for($user)->create();
        $automation = $this->createAutomationWithWorkflow($user, [
            ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
            ['id' => 'action-1', 'type' => 'action', 'position' => ['x' => 0, 'y' => 280], 'data' => ['action_type' => 'add_tag', 'value' => 1]],
        ], [
            ['id' => 'e1', 'source' => 'trigger-1', 'target' => 'action-1'],
        ]);

        $enrollment = $this->engine->enroll($automation, $contact);

        $this->assertNotNull($enrollment);
        $this->assertSame('active', $enrollment->status);
        $this->assertSame($contact->id, $enrollment->contact_id);
        $this->assertCount(1, $enrollment->steps);
        $this->assertSame('action-1', $enrollment->steps->first()->node_id);
        $this->assertSame('pending', $enrollment->steps->first()->status);
    }

    public function test_enroll_prevents_duplicate_enrollment(): void
    {
        $user = User::factory()->create();
        $contact = Contact::factory()->for($user)->create();
        $automation = $this->createAutomationWithWorkflow($user, [
            ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
        ], []);

        $this->engine->enroll($automation, $contact);
        $second = $this->engine->enroll($automation, $contact);

        $this->assertNull($second);
        $this->assertSame(1, $automation->enrollments()->count());
    }

    public function test_process_action_node_adds_tag(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $tag = Tag::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();

        $automation = $this->createAutomationWithWorkflow($user, [
            ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
            ['id' => 'action-1', 'type' => 'action', 'position' => ['x' => 0, 'y' => 280], 'data' => ['action_type' => 'add_tag', 'value' => $tag->id]],
        ], [
            ['id' => 'e1', 'source' => 'trigger-1', 'target' => 'action-1'],
        ]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending();

        $contact->refresh();
        $this->assertTrue($contact->tags()->where('tags.id', $tag->id)->exists());

        $enrollment->refresh();
        $this->assertSame('completed', $enrollment->status);
    }

    public function test_process_action_node_removes_tag(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $tag = Tag::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();
        $contact->tags()->attach($tag);

        $automation = $this->createAutomationWithWorkflow($user, [
            ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
            ['id' => 'action-1', 'type' => 'action', 'position' => ['x' => 0, 'y' => 280], 'data' => ['action_type' => 'remove_tag', 'value' => $tag->id]],
        ], [
            ['id' => 'e1', 'source' => 'trigger-1', 'target' => 'action-1'],
        ]);

        $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending();

        $contact->refresh();
        $this->assertFalse($contact->tags()->where('tags.id', $tag->id)->exists());
    }

    public function test_process_action_node_adds_to_list(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $list = MailList::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();

        $automation = $this->createAutomationWithWorkflow($user, [
            ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
            ['id' => 'action-1', 'type' => 'action', 'position' => ['x' => 0, 'y' => 280], 'data' => ['action_type' => 'add_list', 'value' => $list->id]],
        ], [
            ['id' => 'e1', 'source' => 'trigger-1', 'target' => 'action-1'],
        ]);

        $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending();

        $contact->refresh();
        $this->assertTrue($contact->lists()->where('lists.id', $list->id)->exists());
    }

    public function test_process_delay_node_sets_wait_until(): void
    {
        $user = User::factory()->create();
        $contact = Contact::factory()->for($user)->create();

        $automation = $this->createAutomationWithWorkflow($user, [
            ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
            ['id' => 'delay-1', 'type' => 'delay', 'position' => ['x' => 0, 'y' => 280], 'data' => ['duration' => 3, 'unit' => 'days']],
            ['id' => 'action-1', 'type' => 'action', 'position' => ['x' => 0, 'y' => 560], 'data' => ['action_type' => 'add_tag', 'value' => 1]],
        ], [
            ['id' => 'e1', 'source' => 'trigger-1', 'target' => 'delay-1'],
            ['id' => 'e2', 'source' => 'delay-1', 'target' => 'action-1'],
        ]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending();

        $step = $enrollment->steps()->where('node_id', 'delay-1')->first();
        $this->assertSame('waiting', $step->status);
        $this->assertNotNull($step->wait_until);
        $this->assertTrue($step->wait_until->isAfter(now()->addDays(2)));

        // The action step should not exist yet
        $this->assertFalse($enrollment->steps()->where('node_id', 'action-1')->exists());
    }

    public function test_delay_step_resumes_after_wait_time(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $tag = Tag::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();

        $automation = $this->createAutomationWithWorkflow($user, [
            ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
            ['id' => 'delay-1', 'type' => 'delay', 'position' => ['x' => 0, 'y' => 280], 'data' => ['duration' => 1, 'unit' => 'hours']],
            ['id' => 'action-1', 'type' => 'action', 'position' => ['x' => 0, 'y' => 560], 'data' => ['action_type' => 'add_tag', 'value' => $tag->id]],
        ], [
            ['id' => 'e1', 'source' => 'trigger-1', 'target' => 'delay-1'],
            ['id' => 'e2', 'source' => 'delay-1', 'target' => 'action-1'],
        ]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending();

        // Should still be waiting
        $this->assertSame('active', $enrollment->fresh()->status);

        // Travel past the delay
        Carbon::setTestNow(now()->addHours(2));

        $this->engine->processAllPending();

        // The delay step should now be completed and action processed
        $contact->refresh();
        $this->assertTrue($contact->tags()->where('tags.id', $tag->id)->exists());

        $enrollment->refresh();
        $this->assertSame('completed', $enrollment->status);

        Carbon::setTestNow();
    }

    public function test_condition_node_follows_yes_branch(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $tag = Tag::factory()->for($user)->create();
        $yesList = MailList::factory()->for($user)->create();
        $noList = MailList::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();
        $contact->tags()->attach($tag);

        $automation = $this->createAutomationWithWorkflow($user, [
            ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
            ['id' => 'condition-1', 'type' => 'condition', 'position' => ['x' => 0, 'y' => 280], 'data' => ['condition_type' => 'has_tag', 'value' => $tag->id]],
            ['id' => 'action-yes', 'type' => 'action', 'position' => ['x' => -200, 'y' => 560], 'data' => ['action_type' => 'add_list', 'value' => $yesList->id]],
            ['id' => 'action-no', 'type' => 'action', 'position' => ['x' => 200, 'y' => 560], 'data' => ['action_type' => 'add_list', 'value' => $noList->id]],
        ], [
            ['id' => 'e1', 'source' => 'trigger-1', 'target' => 'condition-1'],
            ['id' => 'e2', 'source' => 'condition-1', 'target' => 'action-yes', 'sourceHandle' => 'yes'],
            ['id' => 'e3', 'source' => 'condition-1', 'target' => 'action-no', 'sourceHandle' => 'no'],
        ]);

        $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending(); // condition
        $this->engine->processAllPending(); // action

        $contact->refresh();
        $this->assertTrue($contact->lists()->where('lists.id', $yesList->id)->exists());
        $this->assertFalse($contact->lists()->where('lists.id', $noList->id)->exists());
    }

    public function test_condition_node_follows_no_branch(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $tag = Tag::factory()->for($user)->create();
        $yesList = MailList::factory()->for($user)->create();
        $noList = MailList::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();
        // Contact does NOT have the tag

        $automation = $this->createAutomationWithWorkflow($user, [
            ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
            ['id' => 'condition-1', 'type' => 'condition', 'position' => ['x' => 0, 'y' => 280], 'data' => ['condition_type' => 'has_tag', 'value' => $tag->id]],
            ['id' => 'action-yes', 'type' => 'action', 'position' => ['x' => -200, 'y' => 560], 'data' => ['action_type' => 'add_list', 'value' => $yesList->id]],
            ['id' => 'action-no', 'type' => 'action', 'position' => ['x' => 200, 'y' => 560], 'data' => ['action_type' => 'add_list', 'value' => $noList->id]],
        ], [
            ['id' => 'e1', 'source' => 'trigger-1', 'target' => 'condition-1'],
            ['id' => 'e2', 'source' => 'condition-1', 'target' => 'action-yes', 'sourceHandle' => 'yes'],
            ['id' => 'e3', 'source' => 'condition-1', 'target' => 'action-no', 'sourceHandle' => 'no'],
        ]);

        $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending(); // condition
        $this->engine->processAllPending(); // action

        $contact->refresh();
        $this->assertFalse($contact->lists()->where('lists.id', $yesList->id)->exists());
        $this->assertTrue($contact->lists()->where('lists.id', $noList->id)->exists());
    }

    public function test_nested_conditions_work_correctly(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $tagA = Tag::factory()->for($user)->create();
        $tagB = Tag::factory()->for($user)->create();
        $list = MailList::factory()->for($user)->create();
        $sequence = Sequence::factory()->for($user)->create(['status' => 'live']);
        SequenceStep::factory()->for($sequence)->create(['status' => 'live', 'delay_days' => 0]);

        $contact = Contact::factory()->for($user)->create();
        $contact->tags()->attach($tagA);
        // Contact does NOT have tagB

        $automation = $this->createAutomationWithWorkflow($user, [
            ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
            ['id' => 'cond-1', 'type' => 'condition', 'position' => ['x' => 0, 'y' => 280], 'data' => ['condition_type' => 'has_tag', 'value' => $tagA->id]],
            ['id' => 'cond-2', 'type' => 'condition', 'position' => ['x' => -200, 'y' => 560], 'data' => ['condition_type' => 'has_tag', 'value' => $tagB->id]],
            ['id' => 'action-list', 'type' => 'action', 'position' => ['x' => -400, 'y' => 840], 'data' => ['action_type' => 'add_list', 'value' => $list->id]],
            ['id' => 'action-seq', 'type' => 'action', 'position' => ['x' => 0, 'y' => 840], 'data' => ['action_type' => 'add_sequence', 'value' => $sequence->id]],
        ], [
            ['id' => 'e1', 'source' => 'trigger-1', 'target' => 'cond-1'],
            ['id' => 'e2', 'source' => 'cond-1', 'target' => 'cond-2', 'sourceHandle' => 'yes'],
            ['id' => 'e3', 'source' => 'cond-2', 'target' => 'action-list', 'sourceHandle' => 'yes'],
            ['id' => 'e4', 'source' => 'cond-2', 'target' => 'action-seq', 'sourceHandle' => 'no'],
        ]);

        $enrollment = $this->engine->enroll($automation, $contact);

        // Process first condition (has tagA? YES → go to cond-2)
        $this->engine->processAllPending();
        // Process second condition (has tagB? NO → go to action-seq)
        $this->engine->processAllPending();
        // Process action
        $this->engine->processAllPending();

        $contact->refresh();
        $this->assertFalse($contact->lists()->where('lists.id', $list->id)->exists());
        $this->assertTrue($contact->sequences()->whereKey($sequence->id)->exists());

        // add_sequence now waits for the sequence to finish
        $enrollment->refresh();
        $this->assertSame('active', $enrollment->status);

        $step = $enrollment->steps()->where('node_id', 'action-seq')->first();
        $this->assertSame('waiting', $step->status);
    }

    public function test_multi_step_linear_workflow(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $tag = Tag::factory()->for($user)->create();
        $list = MailList::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();

        $automation = $this->createAutomationWithWorkflow($user, [
            ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
            ['id' => 'action-1', 'type' => 'action', 'position' => ['x' => 0, 'y' => 280], 'data' => ['action_type' => 'add_tag', 'value' => $tag->id]],
            ['id' => 'action-2', 'type' => 'action', 'position' => ['x' => 0, 'y' => 560], 'data' => ['action_type' => 'add_list', 'value' => $list->id]],
        ], [
            ['id' => 'e1', 'source' => 'trigger-1', 'target' => 'action-1'],
            ['id' => 'e2', 'source' => 'action-1', 'target' => 'action-2'],
        ]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending(); // action-1
        $this->engine->processAllPending(); // action-2

        $contact->refresh();
        $this->assertTrue($contact->tags()->where('tags.id', $tag->id)->exists());
        $this->assertTrue($contact->lists()->where('lists.id', $list->id)->exists());
        $this->assertSame('completed', $enrollment->fresh()->status);
    }

    public function test_artisan_command_processes_steps(): void
    {
        $user = User::factory()->create();
        $tag = Tag::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();

        $automation = $this->createAutomationWithWorkflow($user, [
            ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
            ['id' => 'action-1', 'type' => 'action', 'position' => ['x' => 0, 'y' => 280], 'data' => ['action_type' => 'add_tag', 'value' => $tag->id]],
        ], [
            ['id' => 'e1', 'source' => 'trigger-1', 'target' => 'action-1'],
        ]);

        Tenant::run($user->client_id, fn () => $this->engine->enroll($automation, $contact));

        $this->artisan('visual-automations:process')
            ->assertSuccessful();

        $contact->refresh();
        $this->assertTrue(Tenant::run($user->client_id, fn (): bool => $contact->tags()->where('tags.id', $tag->id)->exists()));
    }

    public function test_in_list_condition_evaluates_correctly(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $list = MailList::factory()->for($user)->create();
        $tag = Tag::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();
        $contact->lists()->attach($list);

        $automation = $this->createAutomationWithWorkflow($user, [
            ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
            ['id' => 'cond-1', 'type' => 'condition', 'position' => ['x' => 0, 'y' => 280], 'data' => ['condition_type' => 'in_list', 'value' => $list->id]],
            ['id' => 'action-yes', 'type' => 'action', 'position' => ['x' => -200, 'y' => 560], 'data' => ['action_type' => 'add_tag', 'value' => $tag->id]],
        ], [
            ['id' => 'e1', 'source' => 'trigger-1', 'target' => 'cond-1'],
            ['id' => 'e2', 'source' => 'cond-1', 'target' => 'action-yes', 'sourceHandle' => 'yes'],
        ]);

        $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending(); // condition
        $this->engine->processAllPending(); // action

        $contact->refresh();
        $this->assertTrue($contact->tags()->where('tags.id', $tag->id)->exists());
    }

    public function test_add_sequence_action_waits_for_sequence_to_finish(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $sequence = Sequence::factory()->for($user)->create(['status' => 'live']);
        SequenceStep::factory()->for($sequence)->create(['status' => 'live', 'delay_days' => 0]);
        $tag = Tag::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();

        $automation = $this->createAutomationWithWorkflow($user, [
            ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
            ['id' => 'action-seq', 'type' => 'action', 'position' => ['x' => 0, 'y' => 280], 'data' => ['action_type' => 'add_sequence', 'value' => $sequence->id]],
            ['id' => 'action-tag', 'type' => 'action', 'position' => ['x' => 0, 'y' => 560], 'data' => ['action_type' => 'add_tag', 'value' => $tag->id]],
        ], [
            ['id' => 'e1', 'source' => 'trigger-1', 'target' => 'action-seq'],
            ['id' => 'e2', 'source' => 'action-seq', 'target' => 'action-tag'],
        ]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending();

        // Contact should be in the sequence
        $this->assertTrue($contact->sequences()->whereKey($sequence->id)->exists());

        // Step should be waiting, not completed
        $step = $enrollment->steps()->where('node_id', 'action-seq')->first();
        $this->assertSame('waiting', $step->status);

        // Next action should NOT have been created
        $this->assertFalse($enrollment->steps()->where('node_id', 'action-tag')->exists());

        // Enrollment should still be active
        $this->assertSame('active', $enrollment->fresh()->status);
    }

    public function test_sequence_finished_event_advances_waiting_automation_step(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $sequence = Sequence::factory()->for($user)->create(['status' => 'live']);
        SequenceStep::factory()->for($sequence)->create(['status' => 'live', 'delay_days' => 0]);
        $tag = Tag::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();

        $automation = $this->createAutomationWithWorkflow($user, [
            ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
            ['id' => 'action-seq', 'type' => 'action', 'position' => ['x' => 0, 'y' => 280], 'data' => ['action_type' => 'add_sequence', 'value' => $sequence->id]],
            ['id' => 'action-tag', 'type' => 'action', 'position' => ['x' => 0, 'y' => 560], 'data' => ['action_type' => 'add_tag', 'value' => $tag->id]],
        ], [
            ['id' => 'e1', 'source' => 'trigger-1', 'target' => 'action-seq'],
            ['id' => 'e2', 'source' => 'action-seq', 'target' => 'action-tag'],
        ]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending();

        // Now simulate sequence finishing
        $this->engine->advanceWaitingSequenceSteps($contact, $sequence);

        // The sequence step should now be completed
        $step = $enrollment->steps()->where('node_id', 'action-seq')->first();
        $this->assertSame('completed', $step->fresh()->status);

        // The next action step should now be pending
        $this->assertTrue($enrollment->steps()->where('node_id', 'action-tag')->where('status', 'pending')->exists());

        // Process the tag action
        $this->engine->processAllPending();

        $contact->refresh();
        $this->assertTrue($contact->tags()->where('tags.id', $tag->id)->exists());
        $this->assertSame('completed', $enrollment->fresh()->status);
    }

    public function test_add_sequence_completes_immediately_if_sequence_already_finished(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $sequence = Sequence::factory()->for($user)->create(['status' => 'live']);
        $step = SequenceStep::factory()->for($sequence)->create(['status' => 'live', 'delay_days' => 0]);
        $tag = Tag::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();

        // Contact already in sequence and has the last step delivered
        $contact->sequences()->attach($sequence->id);
        ContactMail::create([
            'uuid' => (string) Str::uuid(),
            'contact_id' => $contact->id,
            'mailable_type' => SequenceStep::class,
            'mailable_id' => $step->id,
            'subject' => 'Test',
            'from_email' => 'test@test.com',
            'from_name' => 'Test',
            'status' => 'delivered',
            'delivered_at' => now(),
            'scheduled_at' => now(),
        ]);

        $automation = $this->createAutomationWithWorkflow($user, [
            ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
            ['id' => 'action-seq', 'type' => 'action', 'position' => ['x' => 0, 'y' => 280], 'data' => ['action_type' => 'add_sequence', 'value' => $sequence->id]],
            ['id' => 'action-tag', 'type' => 'action', 'position' => ['x' => 0, 'y' => 560], 'data' => ['action_type' => 'add_tag', 'value' => $tag->id]],
        ], [
            ['id' => 'e1', 'source' => 'trigger-1', 'target' => 'action-seq'],
            ['id' => 'e2', 'source' => 'action-seq', 'target' => 'action-tag'],
        ]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending(); // should complete add_sequence immediately
        $this->engine->processAllPending(); // should process add_tag

        // Should have advanced past the sequence step
        $seqStep = $enrollment->steps()->where('node_id', 'action-seq')->first();
        $this->assertSame('completed', $seqStep->status);

        $contact->refresh();
        $this->assertTrue($contact->tags()->where('tags.id', $tag->id)->exists());
        $this->assertSame('completed', $enrollment->fresh()->status);
    }

    public function test_add_sequence_completes_when_the_last_step_was_skipped(): void
    {
        $enrollment = $this->enrollWithLastSequenceStepMail('skipped');

        $this->assertSame('completed', $enrollment->steps()->where('node_id', 'action-seq')->first()->status);
    }

    #[DataProvider('finalMailStatuses')]
    public function test_add_sequence_completes_when_the_last_step_will_not_be_delivered(string $status): void
    {
        $enrollment = $this->enrollWithLastSequenceStepMail($status);

        $this->assertSame('completed', $enrollment->steps()->where('node_id', 'action-seq')->first()->status);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function finalMailStatuses(): array
    {
        return [
            'failed' => ['failed'],
            'bounced' => ['bounced'],
            'rejected' => ['rejected'],
        ];
    }

    public function test_add_sequence_wait_ends_when_the_contact_finished_the_sequence_while_the_automation_was_paused(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $sequence = Sequence::factory()->for($user)->create(['status' => 'live']);
        SequenceStep::factory()->for($sequence)->create(['status' => 'live', 'delay_days' => 0]);
        SequenceStep::factory()->for($sequence)->create(['status' => 'live', 'delay_days' => 3]);
        $tag = Tag::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();

        $automation = $this->createAutomationWithWorkflow($user, [
            $this->node('t', 'trigger'),
            $this->node('s', 'action', ['action_type' => 'add_sequence', 'value' => $sequence->id]),
            $this->node('a', 'action', ['action_type' => 'add_tag', 'value' => $tag->id]),
        ], [$this->edge('t', 's'), $this->edge('s', 'a')]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $this->drain(1);
        $this->assertSame('waiting', $enrollment->steps()->where('node_id', 's')->value('status'));

        // The user pauses the automation. Then a filter exit ends the sequence for the contact.
        $automation->update(['status' => 'draft']);
        app(SequenceStepScheduler::class)->exitSequence($contact, $sequence);
        $this->assertNotNull(DB::table('contact_sequence')->where('contact_id', $contact->id)->value('completed_at'));

        // The user resumes the automation. The next tick advances the step.
        $automation->update(['status' => 'live']);
        $this->drain(1);

        $this->assertSame('completed', $enrollment->steps()->where('node_id', 's')->value('status'));
        $this->assertTrue($contact->tags()->whereKey($tag->id)->exists());
    }

    public function test_add_sequence_wait_ends_when_the_pivot_says_that_the_contact_completed_the_sequence(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $sequence = Sequence::factory()->for($user)->create(['status' => 'live']);
        SequenceStep::factory()->for($sequence)->create(['status' => 'live', 'delay_days' => 3]);
        $contact = Contact::factory()->for($user)->create();

        $automation = $this->createAutomationWithWorkflow($user, [
            $this->node('t', 'trigger'),
            $this->node('s', 'action', ['action_type' => 'add_sequence', 'value' => $sequence->id]),
        ], [$this->edge('t', 's')]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $this->drain(1);
        $this->assertSame('waiting', $enrollment->steps()->value('status'));

        // The ContactSequenceFinished event was lost. Only the pivot shows the completion.
        $contact->sequences()->updateExistingPivot($sequence->id, ['completed_at' => now()]);
        $this->travel(VisualAutomationEngine::SEQUENCE_RECHECK_MINUTES + VisualAutomationEngine::SEQUENCE_RECHECK_JITTER_MINUTES)->minutes();
        $this->drain(1);

        $this->assertSame('completed', $enrollment->steps()->value('status'));
        $this->assertSame('completed', $enrollment->fresh()->status);
    }

    public function test_add_sequence_does_not_wait_for_a_contact_that_cannot_be_mailed(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $sequence = Sequence::factory()->for($user)->create(['status' => 'live']);
        SequenceStep::factory()->for($sequence)->create(['status' => 'live', 'delay_days' => 0]);
        $tag = Tag::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create(['sunset_at' => now()]);

        $automation = $this->createAutomationWithWorkflow($user, [
            $this->node('t', 'trigger'),
            $this->node('s', 'action', ['action_type' => 'add_sequence', 'value' => $sequence->id]),
            $this->node('a', 'action', ['action_type' => 'add_tag', 'value' => $tag->id]),
        ], [$this->edge('t', 's'), $this->edge('s', 'a')]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $this->drain(2);

        $this->assertSame(0, ContactMail::where('contact_id', $contact->id)->count());
        $this->assertSame('completed', $enrollment->steps()->where('node_id', 's')->value('status'));
        $this->assertTrue($contact->tags()->whereKey($tag->id)->exists());
    }

    public function test_a_step_that_waits_for_a_sequence_is_polled_once_per_interval_not_on_each_tick(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $sequence = Sequence::factory()->for($user)->create(['status' => 'live']);
        SequenceStep::factory()->for($sequence)->create(['status' => 'live', 'delay_days' => 30]);
        $contact = Contact::factory()->for($user)->create();

        $automation = $this->createAutomationWithWorkflow($user, [
            $this->node('t', 'trigger'),
            $this->node('s', 'action', ['action_type' => 'add_sequence', 'value' => $sequence->id]),
        ], [$this->edge('t', 's')]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $this->drain(1);
        $this->assertSame('waiting', $enrollment->steps()->value('status'));

        $this->travel(1)->minutes();
        $this->assertNotContains($enrollment->id, $this->engine->findProcessableEnrollmentIds()->all());

        $this->travel(VisualAutomationEngine::SEQUENCE_RECHECK_MINUTES + VisualAutomationEngine::SEQUENCE_RECHECK_JITTER_MINUTES)->minutes();
        $this->assertContains($enrollment->id, $this->engine->findProcessableEnrollmentIds()->all());

        // The poll finds the sequence still running and moves the next poll one interval ahead.
        $this->drain(1);
        $this->assertSame('waiting', $enrollment->steps()->value('status'));
        $this->assertNotContains($enrollment->id, $this->engine->findProcessableEnrollmentIds()->all());
    }

    public function test_add_sequence_keeps_waiting_when_the_last_step_is_sent_but_not_delivered(): void
    {
        $enrollment = $this->enrollWithLastSequenceStepMail('sent');

        $this->assertSame('waiting', $enrollment->steps()->where('node_id', 'action-seq')->first()->status);
    }

    private function enrollWithLastSequenceStepMail(string $status): VisualAutomationEnrollment
    {
        $user = User::factory()->create();
        $sequence = Sequence::factory()->for($user)->create(['status' => 'live']);
        $step = SequenceStep::factory()->for($sequence)->create(['status' => 'live', 'delay_days' => 0]);
        $tag = Tag::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();

        $contact->sequences()->attach($sequence->id);
        ContactMail::create([
            'uuid' => (string) Str::uuid(),
            'contact_id' => $contact->id,
            'mailable_type' => SequenceStep::class,
            'mailable_id' => $step->id,
            'subject' => 'Test',
            'from_email' => 'test@test.com',
            'from_name' => 'Test',
            'status' => $status,
            'scheduled_at' => now(),
        ]);

        $automation = $this->createAutomationWithWorkflow($user, [
            ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
            ['id' => 'action-seq', 'type' => 'action', 'position' => ['x' => 0, 'y' => 280], 'data' => ['action_type' => 'add_sequence', 'value' => $sequence->id]],
            ['id' => 'action-tag', 'type' => 'action', 'position' => ['x' => 0, 'y' => 560], 'data' => ['action_type' => 'add_tag', 'value' => $tag->id]],
        ], [
            ['id' => 'e1', 'source' => 'trigger-1', 'target' => 'action-seq'],
            ['id' => 'e2', 'source' => 'action-seq', 'target' => 'action-tag'],
        ]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending();

        return $enrollment;
    }

    public function test_add_sequence_advances_immediately_when_filters_reject_contact(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $requiredTag = Tag::factory()->for($user)->create();
        $sequence = Sequence::factory()->for($user)->create([
            'status' => 'live',
            'filters' => [['category' => 'tags', 'values' => [$requiredTag->name], 'mode' => 'any']],
        ]);
        SequenceStep::factory()->for($sequence)->create(['status' => 'live', 'delay_days' => 0]);
        $resultTag = Tag::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();
        // Contact does NOT have the required tag — filters will reject

        $automation = $this->createAutomationWithWorkflow($user, [
            ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
            ['id' => 'action-seq', 'type' => 'action', 'position' => ['x' => 0, 'y' => 280], 'data' => ['action_type' => 'add_sequence', 'value' => $sequence->id]],
            ['id' => 'action-tag', 'type' => 'action', 'position' => ['x' => 0, 'y' => 560], 'data' => ['action_type' => 'add_tag', 'value' => $resultTag->id]],
        ], [
            ['id' => 'e1', 'source' => 'trigger-1', 'target' => 'action-seq'],
            ['id' => 'e2', 'source' => 'action-seq', 'target' => 'action-tag'],
        ]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending(); // add_sequence — filters reject, should complete immediately
        $this->engine->processAllPending(); // add_tag

        // Contact should NOT be in the sequence
        $this->assertFalse($contact->sequences()->whereKey($sequence->id)->exists());

        // But automation should have advanced past it
        $seqStep = $enrollment->steps()->where('node_id', 'action-seq')->first();
        $this->assertSame('completed', $seqStep->status);

        $contact->refresh();
        $this->assertTrue($contact->tags()->where('tags.id', $resultTag->id)->exists());
        $this->assertSame('completed', $enrollment->fresh()->status);
    }

    public function test_catch_up_sweep_advances_stale_waiting_sequence_steps(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $sequence = Sequence::factory()->for($user)->create(['status' => 'live']);
        SequenceStep::factory()->for($sequence)->create(['status' => 'live', 'delay_days' => 0]);
        $tag = Tag::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();

        $automation = $this->createAutomationWithWorkflow($user, [
            ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
            ['id' => 'action-seq', 'type' => 'action', 'position' => ['x' => 0, 'y' => 280], 'data' => ['action_type' => 'add_sequence', 'value' => $sequence->id]],
            ['id' => 'action-tag', 'type' => 'action', 'position' => ['x' => 0, 'y' => 560], 'data' => ['action_type' => 'add_tag', 'value' => $tag->id]],
        ], [
            ['id' => 'e1', 'source' => 'trigger-1', 'target' => 'action-seq'],
            ['id' => 'e2', 'source' => 'action-seq', 'target' => 'action-tag'],
        ]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending();

        // Step should be waiting
        $step = $enrollment->steps()->where('node_id', 'action-seq')->first();
        $this->assertSame('waiting', $step->status);

        // Simulate the contact being removed from the sequence (e.g., unsubscribed and re-subscribed,
        // or filter enforcement detached them) — the event was missed
        $contact->sequences()->detach($sequence->id);

        // The catch-up sweep polls a waiting step once per interval, not on each tick.
        $this->engine->processAllPending();
        $this->assertSame('waiting', $step->fresh()->status);

        // After the interval, the sweep detects that the contact is no longer in the sequence.
        $this->travel(VisualAutomationEngine::SEQUENCE_RECHECK_MINUTES + VisualAutomationEngine::SEQUENCE_RECHECK_JITTER_MINUTES)->minutes();
        $this->engine->processAllPending();

        $step->refresh();
        $this->assertSame('completed', $step->status);

        // Next step should have been created and processed
        $this->engine->processAllPending();
        $contact->refresh();
        $this->assertTrue($contact->tags()->where('tags.id', $tag->id)->exists());
        $this->assertSame('completed', $enrollment->fresh()->status);
    }

    public function test_node_step_counts_shown_on_show_page(): void
    {
        $user = User::factory()->create();
        $contact1 = Contact::factory()->for($user)->create();
        $contact2 = Contact::factory()->for($user)->create();

        $automation = $this->createAutomationWithWorkflow($user, [
            ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
            ['id' => 'delay-1', 'type' => 'delay', 'position' => ['x' => 0, 'y' => 280], 'data' => ['duration' => 3, 'unit' => 'days']],
            ['id' => 'action-1', 'type' => 'action', 'position' => ['x' => 0, 'y' => 560], 'data' => ['action_type' => 'add_tag', 'value' => 1]],
        ], [
            ['id' => 'e1', 'source' => 'trigger-1', 'target' => 'delay-1'],
            ['id' => 'e2', 'source' => 'delay-1', 'target' => 'action-1'],
        ]);

        // Enroll both contacts and process — both should be waiting at delay-1
        $this->engine->enroll($automation, $contact1);
        $this->engine->enroll($automation, $contact2);
        $this->engine->processAllPending();

        $response = $this->actingAs($user)->get(route('visual-automations.show', $automation));

        $response->assertOk();
        $nodeStepCounts = $response->original->getData()['page']['props']['nodeStepCounts'];
        $this->assertEquals(2, $nodeStepCounts['delay-1']);
    }

    public function test_unsubscribe_action_halts_automation(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $tag = Tag::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();

        $automation = $this->createAutomationWithWorkflow($user, [
            ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
            ['id' => 'action-unsub', 'type' => 'action', 'position' => ['x' => 0, 'y' => 280], 'data' => ['action_type' => 'unsubscribe_contact']],
            ['id' => 'action-tag', 'type' => 'action', 'position' => ['x' => 0, 'y' => 560], 'data' => ['action_type' => 'add_tag', 'value' => $tag->id]],
        ], [
            ['id' => 'e1', 'source' => 'trigger-1', 'target' => 'action-unsub'],
            ['id' => 'e2', 'source' => 'action-unsub', 'target' => 'action-tag'],
        ]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending();

        $contact->refresh();
        $this->assertNotNull($contact->unsubscribed_at);

        // Unsubscribe step completed, but remaining steps skipped
        $unsubStep = $enrollment->steps()->where('node_id', 'action-unsub')->first();
        $this->assertSame('completed', $unsubStep->status);

        // Tag action should NOT have been created or executed
        $this->assertFalse($contact->tags()->where('tags.id', $tag->id)->exists());

        $enrollment->refresh();
        $this->assertSame('completed', $enrollment->status);
    }

    public function test_externally_unsubscribed_contact_skips_remaining_steps(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $tag = Tag::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();

        $automation = $this->createAutomationWithWorkflow($user, [
            ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
            ['id' => 'action-1', 'type' => 'action', 'position' => ['x' => 0, 'y' => 280], 'data' => ['action_type' => 'add_tag', 'value' => $tag->id]],
        ], [
            ['id' => 'e1', 'source' => 'trigger-1', 'target' => 'action-1'],
        ]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $contact->update(['unsubscribed_at' => now()]);
        $this->engine->processAllPending();

        $contact->refresh();
        $this->assertFalse($contact->tags()->where('tags.id', $tag->id)->exists());

        $step = $enrollment->steps()->where('node_id', 'action-1')->first();
        $this->assertSame('skipped', $step->status);

        $enrollment->refresh();
        $this->assertSame('completed', $enrollment->status);
    }

    public function test_job_processes_single_enrollment(): void
    {
        $user = User::factory()->create();
        $tag = Tag::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();

        $automation = $this->createAutomationWithWorkflow($user, [
            ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
            ['id' => 'action-1', 'type' => 'action', 'position' => ['x' => 0, 'y' => 280], 'data' => ['action_type' => 'add_tag', 'value' => $tag->id]],
        ], [
            ['id' => 'e1', 'source' => 'trigger-1', 'target' => 'action-1'],
        ]);

        $enrollment = Tenant::run($user->client_id, fn () => $this->engine->enroll($automation, $contact));

        (new ProcessVisualAutomationEnrollmentJob($enrollment->id))->handle($this->engine);

        $contact->refresh();
        $this->assertTrue(Tenant::run($user->client_id, fn (): bool => $contact->tags()->where('tags.id', $tag->id)->exists()));
        $this->assertSame('completed', $enrollment->fresh()->status);
    }

    public function test_paused_automation_enrollments_are_not_processed(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $tag = Tag::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();

        $automation = $this->createAutomationWithWorkflow($user, [
            ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
            ['id' => 'action-1', 'type' => 'action', 'position' => ['x' => 0, 'y' => 280], 'data' => ['action_type' => 'add_tag', 'value' => $tag->id]],
        ], [
            ['id' => 'e1', 'source' => 'trigger-1', 'target' => 'action-1'],
        ]);

        // The contact enrolls while the automation is live. Then the user pauses it.
        $enrollment = $this->engine->enroll($automation, $contact);
        $automation->update(['status' => 'draft']);
        $processed = $this->engine->processAllPending();

        $this->assertSame(0, $processed);
        $step = $enrollment->steps()->where('node_id', 'action-1')->first();
        $this->assertSame('pending', $step->status);
        $this->assertFalse($contact->tags()->where('tags.id', $tag->id)->exists());

        // Now set to live and process
        $automation->update(['status' => 'live']);
        $processed = $this->engine->processAllPending();

        $this->assertSame(1, $processed);
        $contact->refresh();
        $this->assertTrue($contact->tags()->where('tags.id', $tag->id)->exists());
        $this->assertSame('completed', $enrollment->fresh()->status);
    }

    public function test_advance_waiting_sequence_steps_skips_paused_automation(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $sequence = Sequence::factory()->for($user)->create(['status' => 'live']);
        SequenceStep::factory()->for($sequence)->create(['status' => 'live', 'delay_days' => 0]);
        $tag = Tag::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();

        $automation = $this->createAutomationWithWorkflow($user, [
            ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
            ['id' => 'action-seq', 'type' => 'action', 'position' => ['x' => 0, 'y' => 280], 'data' => ['action_type' => 'add_sequence', 'value' => $sequence->id]],
            ['id' => 'action-tag', 'type' => 'action', 'position' => ['x' => 0, 'y' => 560], 'data' => ['action_type' => 'add_tag', 'value' => $tag->id]],
        ], [
            ['id' => 'e1', 'source' => 'trigger-1', 'target' => 'action-seq'],
            ['id' => 'e2', 'source' => 'action-seq', 'target' => 'action-tag'],
        ]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending();

        // Step should be waiting
        $step = $enrollment->steps()->where('node_id', 'action-seq')->first();
        $this->assertSame('waiting', $step->status);

        // Pause the automation
        $automation->update(['status' => 'draft']);

        // Try to advance — should be skipped because automation is paused
        $this->engine->advanceWaitingSequenceSteps($contact, $sequence);

        $step->refresh();
        $this->assertSame('waiting', $step->status);
        $this->assertFalse($enrollment->steps()->where('node_id', 'action-tag')->exists());
    }

    public function test_duplicate_step_creation_is_handled_gracefully(): void
    {
        $user = User::factory()->create();
        $tag = Tag::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();

        $automation = $this->createAutomationWithWorkflow($user, [
            ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
            ['id' => 'action-1', 'type' => 'action', 'position' => ['x' => 0, 'y' => 280], 'data' => ['action_type' => 'add_tag', 'value' => $tag->id]],
            ['id' => 'action-2', 'type' => 'action', 'position' => ['x' => 0, 'y' => 560], 'data' => ['action_type' => 'add_tag', 'value' => $tag->id]],
        ], [
            ['id' => 'e1', 'source' => 'trigger-1', 'target' => 'action-1'],
            ['id' => 'e2', 'source' => 'action-1', 'target' => 'action-2'],
        ]);

        $enrollment = $this->engine->enroll($automation, $contact);

        // Manually create the step that the engine would create after action-1
        $enrollment->steps()->create([
            'node_id' => 'action-2',
            'status' => 'pending',
        ]);

        // Process action-1 — engine will try to create action-2 step again
        // Should not throw an exception due to unique constraint handling
        $this->engine->processAllPending();

        // Should still only have one step for action-2
        $this->assertSame(1, $enrollment->steps()->where('node_id', 'action-2')->count());
    }

    public function test_enroll_does_not_enroll_an_unsubscribed_contact(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $contact = Contact::factory()->for($user)->create(['unsubscribed_at' => now()]);
        $automation = $this->createAutomationWithWorkflow($user, [$this->node('t', 'trigger'), $this->node('a', 'action')], [$this->edge('t', 'a')]);

        $this->assertNull($this->engine->enroll($automation, $contact));
        $this->assertSame(0, $automation->enrollments()->count());
    }

    public function test_enroll_does_not_enroll_in_a_draft_automation(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $contact = Contact::factory()->for($user)->create();
        $automation = $this->createAutomationWithWorkflow($user, [$this->node('t', 'trigger'), $this->node('a', 'action')], [$this->edge('t', 'a')]);
        $automation->update(['status' => 'draft']);

        $this->assertNull($this->engine->enroll($automation, $contact));
        $this->assertSame(0, $automation->enrollments()->count());
    }

    public function test_enroll_does_not_enroll_a_contact_of_another_client(): void
    {
        $user = User::factory()->create();
        $contact = Contact::factory()->for(User::factory())->create();
        $automation = $this->createAutomationWithWorkflow($user, [$this->node('t', 'trigger'), $this->node('a', 'action')], [$this->edge('t', 'a')]);

        $this->assertNull($this->engine->enroll($automation, $contact));
        $this->assertSame(0, $automation->enrollments()->count());
    }

    public function test_enroll_completes_at_once_when_the_trigger_has_no_edges(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $contact = Contact::factory()->for($user)->create();
        $automation = $this->createAutomationWithWorkflow($user, [$this->node('t', 'trigger')], []);

        $enrollment = $this->engine->enroll($automation, $contact);

        $this->assertSame('completed', $enrollment->fresh()->status);
        $this->assertNotNull($enrollment->fresh()->completed_at);
    }

    public function test_enroll_creates_one_step_for_a_duplicate_trigger_edge(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $contact = Contact::factory()->for($user)->create();
        $automation = $this->createAutomationWithWorkflow($user, [
            $this->node('t', 'trigger'),
            $this->node('a', 'action'),
        ], [$this->edge('t', 'a'), $this->edge('t', 'a')]);

        $enrollment = $this->engine->enroll($automation, $contact);

        $this->assertSame(['a'], $enrollment->steps()->pluck('node_id')->all());
    }

    public function test_a_branch_that_rejoins_a_node_that_already_ran_completes_the_enrollment(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $tagA = Tag::factory()->for($user)->create();
        $tagJ = Tag::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();

        $automation = $this->createAutomationWithWorkflow($user, [
            $this->node('t', 'trigger'),
            $this->node('a', 'action', ['action_type' => 'add_tag', 'value' => $tagA->id]),
            $this->node('d', 'delay', ['duration' => 5, 'unit' => 'minutes']),
            $this->node('j', 'action', ['action_type' => 'add_tag', 'value' => $tagJ->id]),
        ], [$this->edge('t', 'a'), $this->edge('t', 'd'), $this->edge('a', 'j'), $this->edge('d', 'j')]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $this->drain(3);
        $this->travel(10)->minutes();
        $this->drain(3);

        $this->assertSame(0, $enrollment->steps()->whereIn('status', ['pending', 'waiting'])->count());
        $this->assertSame('completed', $enrollment->fresh()->status);
    }

    public function test_an_edge_back_to_a_node_that_already_ran_completes_the_enrollment(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $tag = Tag::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();

        $automation = $this->createAutomationWithWorkflow($user, [
            $this->node('t', 'trigger'),
            $this->node('d', 'delay', ['duration' => 1, 'unit' => 'minutes']),
            $this->node('c', 'condition', ['condition_type' => 'has_tag', 'value' => $tag->id]),
            $this->node('a', 'action', ['action_type' => 'remove_tag', 'value' => $tag->id]),
        ], [$this->edge('t', 'd'), $this->edge('d', 'c'), $this->edge('c', 'a', 'yes'), $this->edge('c', 'd', 'no')]);

        $enrollment = $this->engine->enroll($automation, $contact);
        for ($i = 0; $i < 5; $i++) {
            $this->drain(2);
            $this->travel(2)->minutes();
        }

        $this->assertSame(0, $enrollment->steps()->whereIn('status', ['pending', 'waiting'])->count());
        $this->assertSame('completed', $enrollment->fresh()->status);
    }

    public function test_a_step_for_a_removed_node_is_skipped_and_completes_the_enrollment(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $tag = Tag::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();

        $automation = $this->createAutomationWithWorkflow($user, [
            $this->node('t', 'trigger'),
            $this->node('a', 'action', ['action_type' => 'add_tag', 'value' => $tag->id]),
        ], [$this->edge('t', 'a')]);

        $enrollment = $this->engine->enroll($automation, $contact);

        // The user edits the live workflow and deletes node "a".
        $automation->update(['workflow' => ['nodes' => [$this->node('t', 'trigger')], 'edges' => []]]);
        $this->drain(2);

        $this->assertSame('skipped', $enrollment->steps()->first()->status);
        $this->assertSame('completed', $enrollment->fresh()->status);
    }

    public function test_a_step_with_an_unknown_node_type_is_skipped_and_completes_the_enrollment(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $contact = Contact::factory()->for($user)->create();
        $automation = $this->createAutomationWithWorkflow($user, [$this->node('t', 'trigger'), $this->node('x', 'unknown')], [$this->edge('t', 'x')]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $this->drain(1);

        $this->assertSame('skipped', $enrollment->steps()->first()->status);
        $this->assertSame('completed', $enrollment->fresh()->status);
    }

    public function test_an_action_with_a_deleted_tag_is_skipped_and_the_workflow_continues(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $tag = Tag::factory()->for($user)->create();
        $list = MailList::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();

        $automation = $this->createAutomationWithWorkflow($user, [
            $this->node('t', 'trigger'),
            $this->node('a', 'action', ['action_type' => 'add_tag', 'value' => $tag->id]),
            $this->node('b', 'action', ['action_type' => 'add_list', 'value' => $list->id]),
        ], [$this->edge('t', 'a'), $this->edge('a', 'b')]);

        $enrollment = $this->engine->enroll($automation, $contact);
        // DeleteTag refuses a tag that an automation uses. A direct delete
        // stands for data from before that guard, or a race with the guard.
        $tag->delete();
        Log::spy();

        (new ProcessVisualAutomationEnrollmentJob($enrollment->id))->handle($this->engine);

        $this->assertSame('skipped', $enrollment->steps()->where('node_id', 'a')->value('status'));
        $this->assertTrue($contact->lists()->whereKey($list->id)->exists());
        $this->assertSame('completed', $enrollment->fresh()->status);
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_an_action_does_not_attach_a_tag_of_another_client(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $foreignTag = Tenant::run(User::factory()->create()->client_id, fn (): Tag => Tag::factory()->create());
        $contact = Contact::factory()->for($user)->create();

        $automation = $this->createAutomationWithWorkflow($user, [
            $this->node('t', 'trigger'),
            $this->node('a', 'action', ['action_type' => 'add_tag', 'value' => $foreignTag->id]),
        ], [$this->edge('t', 'a')]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending();

        $this->assertSame('skipped', $enrollment->steps()->where('node_id', 'a')->value('status'));
        $this->assertSame(0, DB::table('contact_tag')->where('contact_id', $contact->id)->count());
        $this->assertSame('completed', $enrollment->fresh()->status);
    }

    public function test_a_chain_of_instant_actions_runs_in_one_tick(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $tags = Tag::factory()->for($user)->count(3)->create();
        $contact = Contact::factory()->for($user)->create();

        $automation = $this->createAutomationWithWorkflow($user, [
            $this->node('t', 'trigger'),
            $this->node('a1', 'action', ['action_type' => 'add_tag', 'value' => $tags[0]->id]),
            $this->node('a2', 'action', ['action_type' => 'add_tag', 'value' => $tags[1]->id]),
            $this->node('a3', 'action', ['action_type' => 'add_tag', 'value' => $tags[2]->id]),
        ], [$this->edge('t', 'a1'), $this->edge('a1', 'a2'), $this->edge('a2', 'a3')]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $processed = $this->engine->processAllPending();

        $this->assertSame(3, $processed);
        $this->assertSame(3, $contact->tags()->count());
        $this->assertSame('completed', $enrollment->fresh()->status);
    }

    public function test_a_delay_stops_the_chain_until_its_wait_ends(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $tags = Tag::factory()->for($user)->count(2)->create();
        $contact = Contact::factory()->for($user)->create();

        $automation = $this->createAutomationWithWorkflow($user, [
            $this->node('t', 'trigger'),
            $this->node('a1', 'action', ['action_type' => 'add_tag', 'value' => $tags[0]->id]),
            $this->node('d', 'delay', ['duration' => 1, 'unit' => 'hours']),
            $this->node('a2', 'action', ['action_type' => 'add_tag', 'value' => $tags[1]->id]),
        ], [$this->edge('t', 'a1'), $this->edge('a1', 'd'), $this->edge('d', 'a2')]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending();

        $this->assertSame('waiting', $enrollment->steps()->where('node_id', 'd')->value('status'));
        $this->assertFalse($enrollment->steps()->where('node_id', 'a2')->exists());

        $this->travel(1)->hours();
        $this->engine->processAllPending();

        $this->assertSame(2, $contact->tags()->count());
        $this->assertSame('completed', $enrollment->fresh()->status);
    }

    public function test_the_enrollment_job_lock_expires(): void
    {
        $this->assertSame(600, (new ProcessVisualAutomationEnrollmentJob(1))->uniqueFor);
    }

    public function test_remove_tag_keeps_a_tag_that_another_process_adds_at_the_same_time(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $removed = Tag::factory()->for($user)->create();
        $concurrent = Tag::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();
        $contact->tags()->attach($removed);

        $automation = $this->createAutomationWithWorkflow($user, [
            $this->node('t', 'trigger'),
            $this->node('a', 'action', ['action_type' => 'remove_tag', 'value' => $removed->id]),
        ], [$this->edge('t', 'a')]);
        $this->engine->enroll($automation, $contact);

        // Another request adds a tag right after the first query of the engine on the tags of the contact.
        $injected = false;
        DB::listen(function (QueryExecuted $query) use (&$injected, $contact, $concurrent): void {
            if (! $injected && str_contains($query->sql, 'contact_tag')) {
                $injected = true;
                DB::table('contact_tag')->insert(['contact_id' => $contact->id, 'tag_id' => $concurrent->id, 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        $this->engine->processAllPending();

        $this->assertTrue($injected);
        $this->assertFalse($contact->tags()->whereKey($removed->id)->exists());
        $this->assertTrue($contact->tags()->whereKey($concurrent->id)->exists());
    }

    public function test_remove_tag_reports_only_the_removed_tag(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $removed = Tag::factory()->for($user)->create();
        $kept = Tag::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();
        $contact->tags()->attach([$removed->id, $kept->id]);

        $automation = $this->createAutomationWithWorkflow($user, [
            $this->node('t', 'trigger'),
            $this->node('a', 'action', ['action_type' => 'remove_tag', 'value' => $removed->id]),
        ], [$this->edge('t', 'a')]);
        $this->engine->enroll($automation, $contact);

        Event::fake([ContactTagsSynced::class]);
        $this->engine->processAllPending();

        Event::assertDispatched(ContactTagsSynced::class, fn (ContactTagsSynced $event): bool => $event->changes === [
            'attached' => [],
            'detached' => [$removed->id],
            'updated' => [],
        ]);
        $this->assertTrue($contact->tags()->whereKey($kept->id)->exists());
    }

    public function test_remove_list_removes_only_that_list(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $removed = MailList::factory()->for($user)->create();
        $kept = MailList::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();
        $contact->lists()->attach([$removed->id, $kept->id]);

        $automation = $this->createAutomationWithWorkflow($user, [
            $this->node('t', 'trigger'),
            $this->node('a', 'action', ['action_type' => 'remove_list', 'value' => $removed->id]),
        ], [$this->edge('t', 'a')]);
        $this->engine->enroll($automation, $contact);

        $this->engine->processAllPending();

        $this->assertSame([$kept->id], $contact->lists()->pluck('lists.id')->all());
    }

    public function test_remove_tag_reports_only_the_tags_that_it_removed(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $removed = Tag::factory()->for($user)->create();
        $gone = Tag::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();
        $contact->tags()->attach([$removed->id, $gone->id]);
        VisualAutomation::factory()->for($user)->live()->create();

        // Another process removes the second tag right after the first query on the tags of the contact.
        $injected = false;
        DB::listen(function (QueryExecuted $query) use (&$injected, $contact, $gone): void {
            if (! $injected && str_contains($query->sql, 'contact_tag')) {
                $injected = true;
                DB::table('contact_tag')->where('contact_id', $contact->id)->where('tag_id', $gone->id)->delete();
            }
        });

        Event::fake([ContactTagsSynced::class]);
        $result = $contact->detachTags([$removed->id, $gone->id]);

        $this->assertTrue($injected);
        $this->assertSame(['attached' => [], 'detached' => [$removed->id], 'updated' => []], $result);
        Event::assertDispatched(ContactTagsSynced::class, fn (ContactTagsSynced $event): bool => $event->changes === $result);
    }

    public function test_remove_tag_fires_no_event_when_another_process_removed_the_tag_first(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $tag = Tag::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();
        VisualAutomation::factory()->for($user)->live()->create();

        Event::fake([ContactTagsSynced::class]);
        $result = $contact->detachTags([$tag->id]);

        $this->assertSame([], $result['detached']);
        Event::assertNotDispatched(ContactTagsSynced::class);
    }

    /**
     * @return array<string, array{int, string, int}>
     */
    public static function legacyDelays(): array
    {
        return [
            '100000 days' => [100000, 'days', 365 * 24 * 60],
            '10 million minutes' => [10000000, 'minutes', 525600],
            '9000 hours' => [9000, 'hours', 8760 * 60],
            'zero hours' => [0, 'hours', 60],
            'an unknown unit counts as days' => [2, 'weeks', 2 * 24 * 60],
        ];
    }

    #[DataProvider('legacyDelays')]
    public function test_a_legacy_delay_waits_at_most_one_year(int $duration, string $unit, int $expectedMinutes): void
    {
        $this->freezeTime();
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $contact = Contact::factory()->for($user)->create();

        // The save rules refuse this delay now, but an old live workflow can still hold it.
        $automation = $this->createAutomationWithWorkflow($user, [
            $this->node('t', 'trigger'),
            $this->node('d', 'delay', ['duration' => $duration, 'unit' => $unit]),
        ], [$this->edge('t', 'd')]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending();

        $step = $enrollment->steps()->where('node_id', 'd')->first();
        $this->assertSame('waiting', $step->status);
        $this->assertSame($expectedMinutes, (int) round(now()->diffInMinutes($step->wait_until)));
    }

    public function test_a_step_that_another_worker_already_ran_does_not_run_again(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $tag = Tag::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();

        $automation = $this->createAutomationWithWorkflow($user, [
            $this->node('t', 'trigger'),
            $this->node('a', 'action', ['action_type' => 'add_tag', 'value' => $tag->id]),
        ], [$this->edge('t', 'a')]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $step = $enrollment->steps()->where('node_id', 'a')->first();

        // A second worker runs the same step after this worker loads it.
        $enrollment->steps()->whereKey($step->id)->update(['status' => 'completed', 'processed_at' => now()]);

        $this->engine->processStep($step, $enrollment);

        $this->assertFalse($contact->tags()->whereKey($tag->id)->exists());
        $this->assertSame('completed', $step->fresh()->status);
    }

    public function test_a_step_left_processing_by_a_killed_worker_runs_again_later(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $tag = Tag::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();

        $automation = $this->createAutomationWithWorkflow($user, [
            $this->node('t', 'trigger'),
            $this->node('a', 'action', ['action_type' => 'add_tag', 'value' => $tag->id]),
        ], [$this->edge('t', 'a')]);

        $enrollment = $this->engine->enroll($automation, $contact);

        // A worker claims the step and then dies before it finishes.
        $enrollment->steps()->where('node_id', 'a')->update(['status' => 'processing']);

        $this->engine->processAllPending();
        $this->assertSame('processing', $enrollment->steps()->where('node_id', 'a')->value('status'));

        $this->travel(VisualAutomationEngine::STALE_PROCESSING_MINUTES + 1)->minutes();
        $this->engine->processAllPending();

        $this->assertTrue($contact->tags()->whereKey($tag->id)->exists());
        $this->assertSame('completed', $enrollment->fresh()->status);
    }

    public function test_a_step_that_fails_is_pending_again_for_the_next_run(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $tag = Tag::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();

        $automation = $this->createAutomationWithWorkflow($user, [
            $this->node('t', 'trigger'),
            $this->node('a', 'action', ['action_type' => 'add_tag', 'value' => $tag->id]),
        ], [$this->edge('t', 'a')]);

        $enrollment = $this->engine->enroll($automation, $contact);
        Event::listen(ContactTagsSynced::class, fn () => throw new RuntimeException('The listener failed.'));

        try {
            $this->engine->processAllPending();
            $this->fail('The step did not throw.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The listener failed.', $exception->getMessage());
        }

        $this->assertSame('pending', $enrollment->steps()->where('node_id', 'a')->value('status'));
        $this->assertSame('active', $enrollment->fresh()->status);
    }

    public function test_the_due_step_columns_have_indexes(): void
    {
        $indexes = collect(Schema::getIndexes('visual_automation_contact_steps'))->pluck('columns')->all();

        $this->assertContains(['status', 'wait_until'], $indexes);
        $this->assertContains(['status', 'next_check_at'], $indexes);
    }

    public function test_an_enrollment_with_several_due_steps_is_listed_once(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $tags = Tag::factory()->for($user)->count(2)->create();
        $contact = Contact::factory()->for($user)->create();

        $automation = $this->createAutomationWithWorkflow($user, [
            $this->node('t', 'trigger'),
            $this->node('a1', 'action', ['action_type' => 'add_tag', 'value' => $tags[0]->id]),
            $this->node('a2', 'action', ['action_type' => 'add_tag', 'value' => $tags[1]->id]),
        ], [$this->edge('t', 'a1'), $this->edge('t', 'a2')]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $paused = $this->createAutomationWithWorkflow($user, [
            $this->node('t', 'trigger'),
            $this->node('a1', 'action', ['action_type' => 'add_tag', 'value' => $tags[0]->id]),
        ], [$this->edge('t', 'a1')]);
        $this->engine->enroll($paused, $contact);
        $paused->update(['status' => VisualAutomation::STATUS_DRAFT]);

        $this->assertSame([$enrollment->id], $this->engine->findProcessableEnrollmentIds()->values()->all());
    }

    public function test_the_next_sequence_poll_has_a_random_delay_of_at_most_ten_minutes(): void
    {
        // The database drops the microseconds of `next_check_at`.
        $this->freezeSecond();
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $sequence = Sequence::factory()->for($user)->create(['status' => 'live']);
        SequenceStep::factory()->for($sequence)->create(['status' => 'live', 'delay_days' => 30]);
        $automation = $this->createAutomationWithWorkflow($user, [
            $this->node('t', 'trigger'),
            $this->node('s', 'action', ['action_type' => 'add_sequence', 'value' => $sequence->id]),
        ], [$this->edge('t', 's')]);

        foreach (Contact::factory()->for($user)->count(10)->create() as $contact) {
            $this->engine->enroll($automation, $contact);
        }
        $this->drain(1);

        $checks = DB::table('visual_automation_contact_steps')->where('status', 'waiting')->pluck('next_check_at')
            ->map(fn (string $checkAt): int => (int) now()->diffInSeconds(Carbon::parse($checkAt)));

        $this->assertCount(10, $checks);
        $this->assertGreaterThan(1, $checks->unique()->count());
        $this->assertGreaterThanOrEqual(VisualAutomationEngine::SEQUENCE_RECHECK_MINUTES * 60, $checks->min());
        $this->assertLessThanOrEqual((VisualAutomationEngine::SEQUENCE_RECHECK_MINUTES + VisualAutomationEngine::SEQUENCE_RECHECK_JITTER_MINUTES) * 60, $checks->max());
    }

    public function test_the_sequence_finished_listener_advances_the_step_with_no_tenant(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $sequence = Sequence::factory()->for($user)->create(['status' => 'live']);
        SequenceStep::factory()->for($sequence)->create(['status' => 'live', 'delay_days' => 30]);
        $tag = Tag::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();

        $automation = $this->createAutomationWithWorkflow($user, [
            $this->node('t', 'trigger'),
            $this->node('s', 'action', ['action_type' => 'add_sequence', 'value' => $sequence->id]),
            $this->node('a', 'action', ['action_type' => 'add_tag', 'value' => $tag->id]),
        ], [$this->edge('t', 's'), $this->edge('s', 'a')]);

        $enrollment = $this->engine->enroll($automation, $contact);
        $this->drain(1);
        $this->assertSame('waiting', $enrollment->steps()->where('node_id', 's')->value('status'));

        // A queued listener can run with no tenant, for example when the dispatcher had none.
        Context::forgetHidden(Tenant::CONTEXT_KEY);
        $this->assertNull(Tenant::id());

        app(AdvanceVisualAutomationOnSequenceFinished::class)->handle(new ContactSequenceFinished($contact, $sequence));

        $this->assertSame('completed', $enrollment->steps()->where('node_id', 's')->value('status'));
        $this->assertSame('pending', $enrollment->steps()->where('node_id', 'a')->value('status'));
    }

    public function test_a_waiting_sequence_step_with_no_sequence_advances(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $tag = Tag::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();

        $automation = $this->createAutomationWithWorkflow($user, [
            $this->node('t', 'trigger'),
            $this->node('s', 'action', ['action_type' => 'add_sequence']),
            $this->node('a', 'action', ['action_type' => 'add_tag', 'value' => $tag->id]),
        ], [$this->edge('t', 's'), $this->edge('s', 'a')]);

        $enrollment = $this->engine->enroll($automation, $contact);

        // An old step waits for a sequence, but its node names no sequence.
        $enrollment->steps()->where('node_id', 's')->update(['status' => 'waiting', 'next_check_at' => null]);

        $this->drain(1);

        $this->assertSame('completed', $enrollment->steps()->where('node_id', 's')->value('status'));
        $this->assertTrue($contact->tags()->whereKey($tag->id)->exists());
        $this->assertSame('completed', $enrollment->fresh()->status);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function node(string $id, string $type, array $data = []): array
    {
        return ['id' => $id, 'type' => $type, 'position' => ['x' => 0, 'y' => 0], 'data' => $data];
    }

    /**
     * @return array<string, string>
     */
    private function edge(string $source, string $target, ?string $handle = null): array
    {
        return array_filter([
            'id' => 'e-'.$source.'-'.$target.'-'.Str::random(4),
            'source' => $source,
            'target' => $target,
            'sourceHandle' => $handle,
        ], fn (?string $value): bool => $value !== null);
    }

    /**
     * Run the engine several times, like several cron ticks.
     */
    private function drain(int $ticks): void
    {
        for ($i = 0; $i < $ticks; $i++) {
            $this->engine->processAllPending();
        }
    }
}

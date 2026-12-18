<?php

namespace Tests\Feature\Mcp;

use App\Enums\SequenceStatus;
use App\Enums\UserRole;
use App\Mcp\Servers\ByoMailerServer;
use App\Mcp\Tools\CreateVisualAutomationTool;
use App\Mcp\Tools\ListVisualAutomationsTool;
use App\Mcp\Tools\SetVisualAutomationStatusTool;
use App\Mcp\Tools\UpdateVisualAutomationTool;
use App\Mcp\Tools\ViewVisualAutomationOptionsTool;
use App\Mcp\Tools\VisualAutomationDetailsTool;
use App\Models\MailList;
use App\Models\Segment;
use App\Models\Sequence;
use App\Models\Tag;
use App\Models\Topic;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Models\VisualAutomationContactStep;
use App\Models\VisualAutomationEnrollment;
use App\Support\VisualAutomationWorkflowValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VisualAutomationToolsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_tools_use_the_documented_names(): void
    {
        $this->assertSame('list-visual-automations', app(ListVisualAutomationsTool::class)->name());
        $this->assertSame('visual-automation-details', app(VisualAutomationDetailsTool::class)->name());
        $this->assertSame('view-visual-automation-options', app(ViewVisualAutomationOptionsTool::class)->name());
        $this->assertSame('create-visual-automation', app(CreateVisualAutomationTool::class)->name());
        $this->assertSame('update-visual-automation', app(UpdateVisualAutomationTool::class)->name());
        $this->assertSame('set-visual-automation-status', app(SetVisualAutomationStatusTool::class)->name());
    }

    public function test_list_returns_only_the_automations_of_the_account_with_counts(): void
    {
        $user = User::factory()->create();
        $welcome = VisualAutomation::factory()->for($user)->live()->create(['name' => 'Welcome flow']);
        VisualAutomation::factory()->for($user)->create(['name' => 'Draft flow']);
        VisualAutomation::factory()->create(['name' => 'Foreign flow']);
        VisualAutomationEnrollment::factory()->for($welcome)->count(2)->create();
        VisualAutomationEnrollment::factory()->for($welcome)->completed()->create();

        ByoMailerServer::actingAs($user)->tool(ListVisualAutomationsTool::class, [])
            ->assertOk()
            ->assertSee(['Welcome flow', 'Draft flow', '"count":2'])
            ->assertDontSee('Foreign flow')
            ->assertStructuredContent(fn ($json) => $json
                ->where('visual_automations.1.id', $welcome->id)
                ->where('visual_automations.1.enrolled_count', 3)
                ->where('visual_automations.1.active_count', 2)
                ->where('visual_automations.1.status', 'live')
                ->etc());

        ByoMailerServer::actingAs($user)->tool(ListVisualAutomationsTool::class, ['status' => 'live'])
            ->assertOk()
            ->assertSee(['Welcome flow', '"count":1'])
            ->assertDontSee('Draft flow');
    }

    public function test_list_pages_with_before_id(): void
    {
        $user = User::factory()->create();
        $automations = VisualAutomation::factory()->for($user)->count(3)->create();

        ByoMailerServer::actingAs($user)->tool(ListVisualAutomationsTool::class, ['limit' => 2])
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json
                ->where('count', 2)
                ->where('has_more', true)
                ->where('next_before_id', $automations[1]->id)
                ->where('visual_automations.0.id', $automations[2]->id)
                ->etc());

        ByoMailerServer::actingAs($user)->tool(ListVisualAutomationsTool::class, ['limit' => 2, 'before_id' => $automations[1]->id])
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json
                ->where('count', 1)
                ->where('has_more', false)
                ->where('next_before_id', null)
                ->where('visual_automations.0.id', $automations[0]->id)
                ->etc());
    }

    public function test_details_describes_each_step_with_names_and_the_contacts_now(): void
    {
        $user = User::factory()->create();
        $list = MailList::factory()->for($user)->create(['name' => 'Customers']);
        $tag = Tag::factory()->for($user)->create(['name' => 'VIP']);
        $automation = VisualAutomation::factory()->for($user)->create([
            'workflow' => $this->branchingWorkflow($list->id, $tag->id),
        ]);
        $enrollment = VisualAutomationEnrollment::factory()->for($automation)->create();
        $enrollment->steps()->create(['node_id' => 'delay-1', 'status' => VisualAutomationContactStep::STATUS_WAITING]);
        $enrollment->steps()->create(['node_id' => 'condition-1', 'status' => VisualAutomationContactStep::STATUS_COMPLETED]);

        ByoMailerServer::actingAs($user)->tool(VisualAutomationDetailsTool::class, ['visual_automation_id' => $automation->id])
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json
                ->where('id', $automation->id)
                ->where('contacts_now', 1)
                ->where('steps.0.description', "Step 1 (Trigger): When a contact is added to the list \"Customers\" (#{$list->id}). Then step 2.")
                ->where('steps.1.description', 'Step 2 (Delay): Wait 2 days. Then step 3.')
                ->where('steps.1.contacts_now', 1)
                ->where('steps.2.description', "Step 3 (Condition): Does the contact have the tag \"VIP\" (#{$tag->id})? Yes: step 4. No: step 5.")
                ->where('steps.2.record', ['type' => 'tag', 'id' => $tag->id, 'name' => 'VIP'])
                ->where('steps.2.contacts_now', 0)
                ->where('steps.3.description', 'Step 4 (Action): Unsubscribe the contact. Then the workflow ends.')
                ->where('steps.4.description', 'Step 5 (Action): Add the tag #999999 (deleted) to the contact. Then the workflow ends.')
                ->where('workflow.nodes.0.id', 'trigger-1')
                ->etc());
    }

    public function test_details_hides_the_automations_of_another_account(): void
    {
        $user = User::factory()->create();
        $foreign = VisualAutomation::factory()->create();

        ByoMailerServer::actingAs($user)->tool(VisualAutomationDetailsTool::class, ['visual_automation_id' => $foreign->id])
            ->assertHasErrors(["No visual automation found with id {$foreign->id}."]);
    }

    public function test_options_read_the_types_from_the_validator_and_list_the_records_of_the_account(): void
    {
        $user = User::factory()->create();
        $list = MailList::factory()->for($user)->create(['name' => 'Customers']);
        Tag::factory()->for($user)->create(['name' => 'VIP']);
        Topic::factory()->create(['client_id' => $user->client_id, 'list_id' => $list->id, 'name' => 'Product news']);
        Sequence::factory()->for($user)->create(['name' => 'Onboarding']);
        Segment::factory()->create(['client_id' => $user->client_id, 'name' => 'Big buyers']);
        Tag::factory()->create(['name' => 'Foreign tag']);

        $response = ByoMailerServer::actingAs($user)->tool(ViewVisualAutomationOptionsTool::class, [])
            ->assertOk()
            ->assertSee(['Customers', 'VIP', 'Product news', 'Onboarding', 'Big buyers'])
            ->assertDontSee('Foreign tag');

        foreach ([...VisualAutomationWorkflowValidator::TRIGGER_TYPES, ...VisualAutomationWorkflowValidator::ACTION_TYPES, ...VisualAutomationWorkflowValidator::CONDITION_TYPES] as $kind) {
            $response->assertSee('"kind":"'.$kind.'"');
        }

        $response->assertStructuredContent(fn ($json) => $json
            ->where('node_types.0.type', 'trigger')
            ->where('node_types.0.kind_field', 'trigger_type')
            ->where('data_fields.unit.allowed_values', array_keys(VisualAutomationWorkflowValidator::MAX_DELAY))
            ->etc());
    }

    public function test_create_saves_a_draft_with_the_dashboard_rules(): void
    {
        $user = User::factory()->create();
        $list = MailList::factory()->for($user)->create();
        $tag = Tag::factory()->for($user)->create();

        ByoMailerServer::actingAs($user)->tool(CreateVisualAutomationTool::class, [
            'name' => 'Tag new readers',
            'workflow' => $this->branchingWorkflow($list->id, $tag->id, missingTagId: $tag->id),
            'status' => 'live',
        ])->assertOk()->assertSee(['Tag new readers', '"status":"draft"']);

        $automation = VisualAutomation::query()->sole();
        $this->assertSame($user->client_id, $automation->client_id);
        $this->assertSame($user->id, $automation->user_id);
        $this->assertSame(VisualAutomation::STATUS_DRAFT, $automation->status);
        $this->assertCount(5, $automation->workflow['nodes']);
    }

    public function test_create_returns_readable_errors_and_saves_nothing(): void
    {
        $user = User::factory()->create();
        $list = MailList::factory()->for($user)->create();
        $foreignTag = Tag::factory()->create();
        $workflow = $this->branchingWorkflow($list->id, $foreignTag->id, missingTagId: $foreignTag->id);
        $workflow['nodes'][1]['data']['duration'] = 400;
        unset($workflow['nodes'][2]['data']['value']);

        ByoMailerServer::actingAs($user)->tool(CreateVisualAutomationTool::class, [
            'name' => 'Broken',
            'workflow' => $workflow,
        ])->assertHasErrors([
            'Step 2 (Delay): A delay can be at most 365 days, 8760 hours or 525600 minutes.',
            'Step 3 (Condition): A step has no tag.',
            'One or more selected tags are deleted or do not belong to your account.',
        ]);

        $this->assertSame(0, VisualAutomation::query()->count());
    }

    public function test_update_changes_a_draft_and_keeps_the_fields_that_are_not_passed(): void
    {
        $user = User::factory()->create();
        $list = MailList::factory()->for($user)->create();
        $tag = Tag::factory()->for($user)->create();
        $workflow = $this->branchingWorkflow($list->id, $tag->id, missingTagId: $tag->id);
        $automation = VisualAutomation::factory()->for($user)->create(['name' => 'Old name', 'workflow' => $workflow]);

        ByoMailerServer::actingAs($user)->tool(UpdateVisualAutomationTool::class, [
            'visual_automation_id' => $automation->id,
            'name' => 'New name',
        ])->assertOk()->assertSee('New name');

        $automation->refresh();
        $this->assertSame('New name', $automation->name);
        $this->assertSame($workflow['nodes'][0]['id'], $automation->workflow['nodes'][0]['id']);
        $this->assertCount(5, $automation->workflow['nodes']);
    }

    public function test_update_refuses_a_live_automation_and_names_the_status_tool(): void
    {
        $user = User::factory()->create();
        $automation = VisualAutomation::factory()->for($user)->live()->create(['name' => 'Running']);

        ByoMailerServer::actingAs($user)->tool(UpdateVisualAutomationTool::class, [
            'visual_automation_id' => $automation->id,
            'name' => 'Changed',
        ])->assertHasErrors(['This automation is live. Pause it before you change it.', 'set-visual-automation-status']);

        $this->assertSame('Running', $automation->fresh()->name);
    }

    public function test_update_refuses_an_invalid_workflow_and_another_account(): void
    {
        $user = User::factory()->create();
        $automation = VisualAutomation::factory()->for($user)->create();
        $foreign = VisualAutomation::factory()->create();

        ByoMailerServer::actingAs($user)->tool(UpdateVisualAutomationTool::class, [
            'visual_automation_id' => $automation->id,
            'workflow' => ['nodes' => [], 'edges' => []],
        ])->assertHasErrors(['No change was saved.']);

        ByoMailerServer::actingAs($user)->tool(UpdateVisualAutomationTool::class, [
            'visual_automation_id' => $foreign->id,
            'name' => 'Stolen',
        ])->assertHasErrors(["No visual automation found with id {$foreign->id}."]);

        $this->assertNotSame('Stolen', $foreign->fresh()->name);
    }

    public function test_status_preview_saves_nothing_and_the_confirmed_call_activates(): void
    {
        $user = User::factory()->create();
        $list = MailList::factory()->for($user)->create();
        $tag = Tag::factory()->for($user)->create();
        $sequence = Sequence::factory()->for($user)->create(['name' => 'Onboarding', 'status' => SequenceStatus::Live]);
        $workflow = $this->branchingWorkflow($list->id, $tag->id, missingTagId: $tag->id);
        $workflow['nodes'][4]['data'] = ['action_type' => 'add_sequence', 'value' => $sequence->id];
        $automation = VisualAutomation::factory()->for($user)->create(['workflow' => $workflow]);
        VisualAutomationEnrollment::factory()->for($automation)->create();

        $arguments = ['visual_automation_id' => $automation->id, 'status' => 'live'];

        ByoMailerServer::actingAs($user)->tool(SetVisualAutomationStatusTool::class, $arguments)
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json
                ->where('applied', false)
                ->where('change', 'activate')
                ->where('active_count', 1)
                ->where('target_sequences.0.name', 'Onboarding')
                ->where('warnings.0', 'A delay that ended while the automation was paused continues at once.')
                ->etc());

        $this->assertSame(VisualAutomation::STATUS_DRAFT, $automation->fresh()->status);

        ByoMailerServer::actingAs($user)->tool(SetVisualAutomationStatusTool::class, [...$arguments, 'confirm_live' => true])
            ->assertOk()
            ->assertSee(['"applied":true', '"status":"live"']);

        $this->assertSame(VisualAutomation::STATUS_LIVE, $automation->fresh()->status);
    }

    public function test_status_lists_the_activation_problems_and_saves_nothing(): void
    {
        $user = User::factory()->create();
        $list = MailList::factory()->for($user)->create();
        $tag = Tag::factory()->for($user)->create();
        $sequence = Sequence::factory()->for($user)->create(['status' => SequenceStatus::Draft]);
        $workflow = $this->branchingWorkflow($list->id, $tag->id, missingTagId: $tag->id);
        $workflow['nodes'][4]['data'] = ['action_type' => 'add_sequence', 'value' => $sequence->id];
        $automation = VisualAutomation::factory()->for($user)->create(['workflow' => $workflow]);

        ByoMailerServer::actingAs($user)->tool(SetVisualAutomationStatusTool::class, [
            'visual_automation_id' => $automation->id,
            'status' => 'live',
            'confirm_live' => true,
        ])->assertHasErrors(['cannot go live', 'The selected sequence must be live before it can be used in an automation.']);

        $this->assertSame(VisualAutomation::STATUS_DRAFT, $automation->fresh()->status);
    }

    public function test_status_pauses_a_live_automation_after_the_confirmation(): void
    {
        $user = User::factory()->create();
        $automation = VisualAutomation::factory()->for($user)->live()->create();

        ByoMailerServer::actingAs($user)->tool(SetVisualAutomationStatusTool::class, [
            'visual_automation_id' => $automation->id,
            'status' => 'draft',
        ])->assertOk()->assertSee(['"change":"pause"', '"applied":false']);

        $this->assertSame(VisualAutomation::STATUS_LIVE, $automation->fresh()->status);

        ByoMailerServer::actingAs($user)->tool(SetVisualAutomationStatusTool::class, [
            'visual_automation_id' => $automation->id,
            'status' => 'draft',
            'confirm_live' => true,
        ])->assertOk()->assertSee('"applied":true');

        $this->assertSame(VisualAutomation::STATUS_DRAFT, $automation->fresh()->status);

        ByoMailerServer::actingAs($user)->tool(SetVisualAutomationStatusTool::class, [
            'visual_automation_id' => $automation->id,
            'status' => 'draft',
        ])->assertOk()->assertSee('is already draft. Nothing changed.');
    }

    public function test_status_hides_the_automations_of_another_account(): void
    {
        $user = User::factory()->create();
        $foreign = VisualAutomation::factory()->live()->create();

        ByoMailerServer::actingAs($user)->tool(SetVisualAutomationStatusTool::class, [
            'visual_automation_id' => $foreign->id,
            'status' => 'draft',
            'confirm_live' => true,
        ])->assertHasErrors(["No visual automation found with id {$foreign->id}."]);

        $this->assertSame(VisualAutomation::STATUS_LIVE, $foreign->fresh()->status);
    }

    public function test_a_viewer_can_read_but_cannot_write(): void
    {
        $admin = User::factory()->create();
        $viewer = User::factory()->create(['client_id' => $admin->client_id, 'role' => UserRole::Viewer->value]);
        $automation = VisualAutomation::factory()->for($admin)->create(['name' => 'Shared flow']);

        ByoMailerServer::actingAs($viewer)->tool(ListVisualAutomationsTool::class, [])->assertOk()->assertSee('Shared flow');
        ByoMailerServer::actingAs($viewer)->tool(VisualAutomationDetailsTool::class, ['visual_automation_id' => $automation->id])->assertOk();
        ByoMailerServer::actingAs($viewer)->tool(ViewVisualAutomationOptionsTool::class, [])->assertOk();

        ByoMailerServer::actingAs($viewer)->tool(CreateVisualAutomationTool::class, ['name' => 'Blocked', 'workflow' => []])->assertHasErrors();
        ByoMailerServer::actingAs($viewer)->tool(UpdateVisualAutomationTool::class, ['visual_automation_id' => $automation->id, 'name' => 'Blocked'])->assertHasErrors();
        ByoMailerServer::actingAs($viewer)->tool(SetVisualAutomationStatusTool::class, ['visual_automation_id' => $automation->id, 'status' => 'live', 'confirm_live' => true])->assertHasErrors();

        $this->assertSame('Shared flow', $automation->fresh()->name);
        $this->assertSame(1, VisualAutomation::query()->count());
    }

    /**
     * A trigger, a delay, a condition with a yes and a no branch, and two actions.
     *
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>}
     */
    private function branchingWorkflow(int $listId, int $tagId, int $missingTagId = 999999): array
    {
        return [
            'nodes' => [
                ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => ['trigger_type' => 'contact_added_to_list', 'value' => $listId]],
                ['id' => 'delay-1', 'type' => 'delay', 'position' => ['x' => 0, 'y' => 200], 'data' => ['duration' => 2, 'unit' => 'days']],
                ['id' => 'condition-1', 'type' => 'condition', 'position' => ['x' => 0, 'y' => 400], 'data' => ['condition_type' => 'has_tag', 'value' => $tagId]],
                ['id' => 'action-1', 'type' => 'action', 'position' => ['x' => -200, 'y' => 600], 'data' => ['action_type' => 'unsubscribe_contact']],
                ['id' => 'action-2', 'type' => 'action', 'position' => ['x' => 200, 'y' => 600], 'data' => ['action_type' => 'add_tag', 'value' => $missingTagId]],
            ],
            'edges' => [
                ['id' => 'edge-1', 'source' => 'trigger-1', 'target' => 'delay-1'],
                ['id' => 'edge-2', 'source' => 'delay-1', 'target' => 'condition-1'],
                ['id' => 'edge-3', 'source' => 'condition-1', 'target' => 'action-1', 'sourceHandle' => 'yes'],
                ['id' => 'edge-4', 'source' => 'condition-1', 'target' => 'action-2', 'sourceHandle' => 'no'],
            ],
        ];
    }
}

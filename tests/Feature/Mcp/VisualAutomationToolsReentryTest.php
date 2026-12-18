<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Servers\ByoMailerServer;
use App\Mcp\Tools\CreateVisualAutomationTool;
use App\Mcp\Tools\ListVisualAutomationsTool;
use App\Mcp\Tools\UpdateVisualAutomationTool;
use App\Mcp\Tools\ViewVisualAutomationOptionsTool;
use App\Mcp\Tools\VisualAutomationDetailsTool;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Support\VisualAutomationReentry;
use App\Support\VisualAutomationWorkflowValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The MCP tools of visual automations with the re-entry setting and the
 * start_automation action.
 */
class VisualAutomationToolsReentryTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $actionData
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>}
     */
    private static function workflow(array $actionData = ['action_type' => 'unsubscribe_contact']): array
    {
        return [
            'nodes' => [
                ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => ['trigger_type' => 'api']],
                ['id' => 'action-1', 'type' => 'action', 'position' => ['x' => 0, 'y' => 200], 'data' => $actionData],
            ],
            'edges' => [['id' => 'edge-1', 'source' => 'trigger-1', 'target' => 'action-1']],
        ];
    }

    public function test_create_saves_the_re_entry_setting(): void
    {
        $user = User::factory()->create();

        ByoMailerServer::actingAs($user)->tool(CreateVisualAutomationTool::class, [
            'name' => 'Repeat buyers',
            'workflow' => self::workflow(),
            'reentry' => VisualAutomationReentry::AFTER_EXIT,
            'reentry_wait_days' => 30,
        ])->assertOk()
            ->assertStructuredContent(fn ($json) => $json
                ->where('reentry', 'after_exit')
                ->where('reentry_wait_days', 30)
                ->etc());

        $automation = VisualAutomation::query()->sole();
        $this->assertSame('after_exit', $automation->reentry);
        $this->assertSame(30, (int) $automation->reentry_wait_days);
    }

    public function test_create_without_re_entry_uses_never(): void
    {
        $user = User::factory()->create();

        ByoMailerServer::actingAs($user)->tool(CreateVisualAutomationTool::class, [
            'name' => 'Welcome',
            'workflow' => self::workflow(),
        ])->assertOk()
            ->assertStructuredContent(fn ($json) => $json
                ->where('reentry', 'never')
                ->where('reentry_wait_days', null)
                ->etc());
    }

    public function test_create_returns_the_re_entry_errors_and_saves_nothing(): void
    {
        $user = User::factory()->create();

        ByoMailerServer::actingAs($user)->tool(CreateVisualAutomationTool::class, [
            'name' => 'Bad',
            'workflow' => self::workflow(),
            'reentry' => 'always',
            'reentry_wait_days' => -1,
        ])->assertHasErrors([VisualAutomationReentry::MODE_MESSAGE, VisualAutomationReentry::WAIT_MESSAGE]);

        $this->assertSame(0, VisualAutomation::query()->count());
    }

    public function test_update_keeps_the_stored_setting_and_never_clears_the_wait(): void
    {
        $user = User::factory()->create();
        $automation = VisualAutomation::factory()->for($user)->create([
            'workflow' => self::workflow(),
            'reentry' => VisualAutomationReentry::AFTER_EXIT,
            'reentry_wait_days' => 5,
        ]);

        ByoMailerServer::actingAs($user)->tool(UpdateVisualAutomationTool::class, [
            'visual_automation_id' => $automation->id,
            'name' => 'Renamed',
        ])->assertOk();

        $automation->refresh();
        $this->assertSame('after_exit', $automation->reentry);
        $this->assertSame(5, (int) $automation->reentry_wait_days);

        ByoMailerServer::actingAs($user)->tool(UpdateVisualAutomationTool::class, [
            'visual_automation_id' => $automation->id,
            'reentry' => VisualAutomationReentry::NEVER,
        ])->assertOk();

        $automation->refresh();
        $this->assertSame('never', $automation->reentry);
        $this->assertNull($automation->reentry_wait_days);
    }

    public function test_update_refuses_a_step_that_starts_its_own_automation(): void
    {
        $user = User::factory()->create();
        $automation = VisualAutomation::factory()->for($user)->create(['workflow' => self::workflow()]);

        ByoMailerServer::actingAs($user)->tool(UpdateVisualAutomationTool::class, [
            'visual_automation_id' => $automation->id,
            'workflow' => self::workflow(['action_type' => 'start_automation', 'value' => $automation->id]),
        ])->assertHasErrors([VisualAutomationWorkflowValidator::SELF_START_MESSAGE]);

        $this->assertSame('unsubscribe_contact', $automation->fresh()->workflow['nodes'][1]['data']['action_type']);
    }

    public function test_list_shows_the_re_entry_setting(): void
    {
        $user = User::factory()->create();
        VisualAutomation::factory()->for($user)->create([
            'reentry' => VisualAutomationReentry::AFTER_EXIT,
            'reentry_wait_days' => 2,
        ]);

        ByoMailerServer::actingAs($user)->tool(ListVisualAutomationsTool::class, [])
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json
                ->where('visual_automations.0.reentry', 'after_exit')
                ->where('visual_automations.0.reentry_wait_days', 2)
                ->etc());
    }

    public function test_the_options_describe_the_new_kinds_in_plain_words(): void
    {
        $user = User::factory()->create();

        ByoMailerServer::actingAs($user)->tool(ViewVisualAutomationOptionsTool::class, [])
            ->assertOk()
            ->assertSee([
                'When an API call starts the automation for a contact.',
                'Start the automation for the contact.',
                'Send the contact data to a webhook address.',
                'Does the contact match the segment?',
                'A workflow has 1 to 5 trigger nodes.',
            ]);
    }

    public function test_details_name_the_target_of_a_start_automation_step(): void
    {
        $user = User::factory()->create();
        $target = VisualAutomation::factory()->for($user)->create(['name' => 'Nurture']);
        $automation = VisualAutomation::factory()->for($user)->create([
            'workflow' => self::workflow(['action_type' => 'start_automation', 'value' => $target->id]),
        ]);

        ByoMailerServer::actingAs($user)->tool(VisualAutomationDetailsTool::class, ['visual_automation_id' => $automation->id])
            ->assertOk()
            ->assertSee("Step 2 (Action): Start the automation \\\"Nurture\\\" (#{$target->id}) for the contact.");
    }

    public function test_the_tool_schema_lists_the_re_entry_fields(): void
    {
        $schema = (string) json_encode(app(CreateVisualAutomationTool::class)->toArray());

        $this->assertStringContainsString('"reentry"', $schema);
        $this->assertStringContainsString('"after_exit"', $schema);
        $this->assertStringContainsString('"reentry_wait_days"', $schema);
    }
}

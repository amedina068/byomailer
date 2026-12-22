<?php

namespace Tests\Feature;

use App\Mcp\Servers\ByoMailerServer;
use App\Mcp\Tools\CreateVisualAutomationTool;
use App\Mcp\Tools\UpdateVisualAutomationTool;
use App\Mcp\Tools\ViewVisualAutomationOptionsTool;
use App\Mcp\Tools\VisualAutomationDetailsTool;
use App\Models\MailList;
use App\Models\Tag;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Support\VisualAutomationGoalRules;
use App\Support\VisualAutomationWorkflowCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The REST API and the MCP tools read and write the goals and the exit
 * conditions with the save rules of the dashboard.
 */
class VisualAutomationGoalApiAndMcpTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Tag $tag;

    private MailList $list;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->tag = Tag::factory()->for($this->user)->create();
        $this->list = MailList::factory()->for($this->user)->create();
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function workflow(array $rules = []): array
    {
        return [
            'nodes' => [
                ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => ['trigger_type' => 'api']],
                ['id' => 'action-1', 'type' => 'action', 'position' => ['x' => 0, 'y' => 200], 'data' => ['action_type' => 'add_tag', 'value' => $this->tag->id]],
            ],
            'edges' => [['id' => 'edge-1', 'source' => 'trigger-1', 'target' => 'action-1']],
            ...$rules,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(): array
    {
        return [
            'goals' => [['type' => 'has_tag', 'value' => $this->tag->id]],
            'exit_conditions' => [['type' => 'in_list', 'value' => $this->list->id]],
        ];
    }

    public function test_the_api_saves_and_returns_the_rules(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        $id = $this->postJson('/api/v1/visual-automations', ['name' => 'Flow', 'workflow' => $this->workflow($this->rules())])
            ->assertCreated()
            ->assertJsonPath('data.workflow.goals.0.type', 'has_tag')
            ->assertJsonPath('data.workflow.exit_conditions.0.value', $this->list->id)
            ->json('data.id');

        $this->getJson("/api/v1/visual-automations/{$id}")
            ->assertOk()
            ->assertJsonPath('data.workflow.goals.0.value', $this->tag->id);
    }

    public function test_an_api_update_without_a_workflow_keeps_the_rules(): void
    {
        Sanctum::actingAs($this->user, ['*']);
        $automation = VisualAutomation::factory()->for($this->user)->create(['workflow' => $this->workflow($this->rules())]);

        $this->patchJson("/api/v1/visual-automations/{$automation->id}", ['name' => 'Renamed'])->assertOk();

        $this->assertSame($this->rules()['goals'], $automation->fresh()->workflow['goals']);
    }

    public function test_the_api_refuses_a_rule_with_a_record_of_another_client(): void
    {
        Sanctum::actingAs($this->user, ['*']);
        $foreignList = MailList::factory()->for(User::factory()->create())->create();

        $this->postJson('/api/v1/visual-automations', [
            'name' => 'Flow',
            'workflow' => $this->workflow(['exit_conditions' => [['type' => 'in_list', 'value' => $foreignList->id]]]),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['workflow.exit_conditions' => 'One or more exit conditions use a list that is deleted or does not belong to your account.']);

        $this->assertSame(0, VisualAutomation::query()->count());
    }

    public function test_the_mcp_tools_save_and_show_the_rules(): void
    {
        ByoMailerServer::actingAs($this->user)->tool(CreateVisualAutomationTool::class, [
            'name' => 'Flow',
            'workflow' => $this->workflow($this->rules()),
        ])->assertOk();

        $automation = VisualAutomation::query()->sole();
        $this->assertSame($this->rules()['exit_conditions'], $automation->workflow['exit_conditions']);

        ByoMailerServer::actingAs($this->user)->tool(VisualAutomationDetailsTool::class, ['visual_automation_id' => $automation->id])
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json
                ->where('workflow.goals.0.value', $this->tag->id)
                ->etc());
    }

    public function test_the_mcp_update_refuses_a_rule_of_another_client_and_saves_nothing(): void
    {
        $automation = VisualAutomation::factory()->for($this->user)->create(['workflow' => $this->workflow()]);
        $foreignTag = Tag::factory()->for(User::factory()->create())->create();

        ByoMailerServer::actingAs($this->user)->tool(UpdateVisualAutomationTool::class, [
            'visual_automation_id' => $automation->id,
            'workflow' => $this->workflow(['goals' => [['type' => 'has_tag', 'value' => $foreignTag->id]]]),
        ])->assertHasErrors(['One or more goals use a tag that is deleted or does not belong to your account.']);

        $this->assertArrayNotHasKey('goals', $automation->fresh()->workflow);
    }

    public function test_the_mcp_options_and_schema_describe_the_rules(): void
    {
        ByoMailerServer::actingAs($this->user)->tool(ViewVisualAutomationOptionsTool::class, [])
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json
                ->where('goals_and_exit_conditions.keys', VisualAutomationGoalRules::KEYS)
                ->where('goals_and_exit_conditions.max_rules', VisualAutomationGoalRules::MAX_RULES)
                ->where('goals_and_exit_conditions.types.0.type', 'has_tag')
                ->where('goals_and_exit_conditions.types.0.value', 'Required tag id.')
                ->etc());

        $schema = (string) json_encode(app(CreateVisualAutomationTool::class)->toArray());
        $this->assertStringContainsString('"goals"', $schema);
        $this->assertStringContainsString('"exit_conditions"', $schema);
        $this->assertStringContainsString('"subscribed_to_topic"', $schema);
    }

    public function test_the_catalog_reads_the_rule_types_from_the_validator(): void
    {
        $this->assertSame(VisualAutomationGoalRules::TYPES, VisualAutomationWorkflowCatalog::ruleTypes());
    }
}

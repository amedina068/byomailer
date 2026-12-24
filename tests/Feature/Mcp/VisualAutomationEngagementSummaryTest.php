<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Servers\ByoMailerServer;
use App\Mcp\Tools\ViewVisualAutomationOptionsTool;
use App\Mcp\Tools\VisualAutomationDetailsTool;
use App\Models\Sequence;
use App\Models\User;
use App\Models\VisualAutomation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The MCP step summary of the opened_email and clicked_email conditions says
 * what the engine does: with no sequence, any email counts.
 */
class VisualAutomationEngagementSummaryTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  list<array<string, mixed>>  $conditions
     */
    private function automation(User $user, array $conditions): VisualAutomation
    {
        $nodes = [['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => ['trigger_type' => 'api']]];

        foreach ($conditions as $index => $data) {
            $nodes[] = ['id' => 'condition-'.($index + 1), 'type' => 'condition', 'position' => ['x' => 0, 'y' => 0], 'data' => $data];
        }

        return VisualAutomation::factory()->for($user)->create(['workflow' => ['nodes' => $nodes, 'edges' => []]]);
    }

    public function test_an_engagement_condition_with_no_sequence_says_that_any_email_counts(): void
    {
        $user = User::factory()->create();
        $automation = $this->automation($user, [
            ['condition_type' => 'opened_email', 'value' => null, 'days' => 7],
            ['condition_type' => 'clicked_email', 'value' => null, 'days' => 1],
        ]);

        ByoMailerServer::actingAs($user)->tool(VisualAutomationDetailsTool::class, ['visual_automation_id' => $automation->id])
            ->assertOk()
            ->assertDontSee('no sequence')
            ->assertStructuredContent(fn ($json) => $json
                ->where('steps.1.description', 'Step 2 (Condition): Did the contact open any email in the last 7 days? Then the workflow ends.')
                ->where('steps.2.description', 'Step 3 (Condition): Did the contact click a link in any email in the last 1 day? Then the workflow ends.')
                ->etc());
    }

    public function test_an_engagement_condition_with_a_sequence_names_the_sequence_and_the_days(): void
    {
        $user = User::factory()->create();
        $sequence = Sequence::factory()->for($user)->create(['name' => 'Onboarding']);
        $automation = $this->automation($user, [
            ['condition_type' => 'opened_email', 'value' => $sequence->id, 'days' => 30],
            ['condition_type' => 'clicked_email', 'value' => $sequence->id, 'days' => 14],
        ]);

        ByoMailerServer::actingAs($user)->tool(VisualAutomationDetailsTool::class, ['visual_automation_id' => $automation->id])
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json
                ->where('steps.1.description', "Step 2 (Condition): Did the contact open an email of the sequence \"Onboarding\" (#{$sequence->id}) in the last 30 days? Then the workflow ends.")
                ->where('steps.2.description', "Step 3 (Condition): Did the contact click a link in an email of the sequence \"Onboarding\" (#{$sequence->id}) in the last 14 days? Then the workflow ends.")
                ->etc());
    }

    public function test_an_engagement_condition_with_no_valid_days_says_that_the_answer_is_always_no(): void
    {
        $user = User::factory()->create();
        $automation = $this->automation($user, [
            ['condition_type' => 'opened_email', 'value' => null],
            ['condition_type' => 'clicked_email', 'value' => null, 'days' => 0],
        ]);

        ByoMailerServer::actingAs($user)->tool(VisualAutomationDetailsTool::class, ['visual_automation_id' => $automation->id])
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json
                ->where('steps.1.description', 'Step 2 (Condition): Did the contact open any email? No number of days is set, so the answer is always No. Then the workflow ends.')
                ->where('steps.2.description', 'Step 3 (Condition): Did the contact click a link in any email? No number of days is set, so the answer is always No. Then the workflow ends.')
                ->etc());
    }

    public function test_the_options_describe_the_engagement_conditions(): void
    {
        $user = User::factory()->create();

        ByoMailerServer::actingAs($user)->tool(ViewVisualAutomationOptionsTool::class, [])
            ->assertOk()
            ->assertSee([
                'Did the contact open an email in the set number of days? If the condition names the sequence, only its emails count. With no sequence, any email counts.',
                'Did the contact click a link in an email in the set number of days? If the condition names the sequence, only its emails count. With no sequence, any email counts.',
            ]);
    }
}

<?php

namespace Tests\Feature;

use App\Models\MailList;
use App\Models\Tag;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Services\VisualAutomationStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A workflow has 1 to 5 triggers. Each trigger is an entry point with its
 * own path, and each one needs a step after it before the automation goes
 * live.
 */
class VisualAutomationEntryPointValidationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function node(string $id, string $type, array $data = []): array
    {
        return ['id' => $id, 'type' => $type, 'position' => ['x' => 0, 'y' => 0], 'data' => $data];
    }

    /**
     * @return array<string, mixed>
     */
    private static function edge(string $source, string $target): array
    {
        return ['id' => "{$source}-{$target}", 'source' => $source, 'target' => $target, 'sourceHandle' => null];
    }

    /**
     * The given number of API triggers, each with one unsubscribe action.
     *
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>}
     */
    private static function workflowWithTriggers(int $count): array
    {
        $nodes = [];
        $edges = [];

        for ($i = 1; $i <= $count; $i++) {
            $nodes[] = self::node("trigger-{$i}", 'trigger', ['trigger_type' => 'api']);
            $nodes[] = self::node("action-{$i}", 'action', ['action_type' => 'unsubscribe_contact']);
            $edges[] = self::edge("trigger-{$i}", "action-{$i}");
        }

        if ($count === 0) {
            $nodes[] = self::node('action-1', 'action', ['action_type' => 'unsubscribe_contact']);
        }

        return ['nodes' => $nodes, 'edges' => $edges];
    }

    /**
     * @param  array<string, mixed>  $workflow
     */
    private function store(User $user, array $workflow): TestResponse
    {
        return $this->actingAs($user)
            ->from(route('visual-automations.create'))
            ->post(route('visual-automations.store'), ['name' => 'Flow', 'workflow' => $workflow]);
    }

    private function activate(VisualAutomation $automation): TestResponse
    {
        return $this->actingAs($automation->user)
            ->from(route('visual-automations.show', $automation))
            ->patch(route('visual-automations.status.update', $automation), ['status' => 'live']);
    }

    /**
     * @return array<string, array{int, bool}>
     */
    public static function triggerCounts(): array
    {
        return [
            'no trigger' => [0, false],
            'one trigger' => [1, true],
            'five triggers' => [5, true],
            'six triggers' => [6, false],
        ];
    }

    #[DataProvider('triggerCounts')]
    public function test_a_workflow_has_one_to_five_triggers(int $count, bool $valid): void
    {
        $user = User::factory()->create();

        $response = $this->store($user, self::workflowWithTriggers($count));

        if ($valid) {
            $response->assertSessionHasNoErrors();
            $this->assertSame(1, VisualAutomation::query()->withoutGlobalScopes()->where('user_id', $user->id)->count());

            return;
        }

        $response->assertSessionHasErrors(['workflow.nodes' => 'A workflow must have 1 to 5 triggers.']);
        $this->assertSame(0, VisualAutomation::query()->withoutGlobalScopes()->where('user_id', $user->id)->count());
    }

    public function test_an_edge_into_a_second_trigger_is_rejected(): void
    {
        $workflow = self::workflowWithTriggers(2);
        $workflow['edges'][] = self::edge('action-1', 'trigger-2');

        $this->store(User::factory()->create(), $workflow)
            ->assertSessionHasErrors(['workflow.edges.2.target' => 'A step cannot connect back to the trigger.']);
    }

    public function test_two_triggers_cannot_join_at_one_step(): void
    {
        $workflow = self::workflowWithTriggers(2);
        $workflow['edges'][1]['target'] = 'action-1';

        $this->store(User::factory()->create(), $workflow)->assertSessionHasErrors('workflow.edges.1.target');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function triggerTypesWithoutRecord(): array
    {
        return [
            'attribute changed' => ['attribute_changed'],
            'contact subscribed' => ['contact_subscribed'],
            'contact resubscribed' => ['contact_resubscribed'],
            'api' => ['api'],
        ];
    }

    #[DataProvider('triggerTypesWithoutRecord')]
    public function test_store_accepts_the_new_trigger_types(string $triggerType): void
    {
        $user = User::factory()->create();

        $this->store($user, [
            'nodes' => [
                self::node('trigger-1', 'trigger', ['trigger_type' => $triggerType, 'value' => null]),
                self::node('action-1', 'action', ['action_type' => 'unsubscribe_contact']),
            ],
            'edges' => [self::edge('trigger-1', 'action-1')],
        ])->assertSessionHasNoErrors();
    }

    public function test_store_keeps_the_attribute_key_of_an_attribute_trigger(): void
    {
        $user = User::factory()->create();

        $this->store($user, [
            'nodes' => [
                self::node('trigger-1', 'trigger', ['trigger_type' => 'attribute_changed', 'attribute_key' => 'plan']),
                self::node('action-1', 'action', ['action_type' => 'unsubscribe_contact']),
            ],
            'edges' => [self::edge('trigger-1', 'action-1')],
        ])->assertSessionHasNoErrors();

        $automation = VisualAutomation::query()->withoutGlobalScopes()->where('user_id', $user->id)->sole();
        $this->assertSame('plan', $automation->workflow['nodes'][0]['data']['attribute_key']);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidAttributeKeys(): array
    {
        return [
            'a key on a tag trigger' => [['trigger_type' => 'tag_added', 'attribute_key' => 'plan']],
            'a key on an action' => [['action_type' => 'unsubscribe_contact', 'attribute_key' => 'plan']],
            'a key that is not a string' => [['trigger_type' => 'attribute_changed', 'attribute_key' => ['plan']]],
            'a key that is too long' => [['trigger_type' => 'attribute_changed', 'attribute_key' => str_repeat('a', 256)]],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('invalidAttributeKeys')]
    public function test_store_rejects_an_invalid_attribute_key(array $data): void
    {
        $type = isset($data['action_type']) ? 'action' : 'trigger';
        $nodes = [self::node('step-1', $type, $data)];

        if ($type === 'action') {
            array_unshift($nodes, self::node('trigger-1', 'trigger', ['trigger_type' => 'api']));
        }

        $this->store(User::factory()->create(), ['nodes' => $nodes, 'edges' => []])
            ->assertSessionHasErrors('workflow.nodes.'.($type === 'action' ? 1 : 0).'.data.attribute_key');
    }

    public function test_activation_is_refused_when_one_of_the_triggers_has_no_next_step(): void
    {
        $user = User::factory()->create();
        $workflow = self::workflowWithTriggers(2);
        $workflow['nodes'][] = self::node('trigger-3', 'trigger', ['trigger_type' => 'contact_subscribed']);
        $automation = VisualAutomation::factory()->for($user)->create(['workflow' => $workflow]);

        $this->activate($automation)->assertSessionHasErrors([
            'status' => 'Step 5 (Trigger): '.VisualAutomationStatusService::NO_FIRST_STEP_MESSAGE,
        ]);

        $this->assertSame('draft', $automation->fresh()->status);
    }

    public function test_activation_succeeds_when_each_trigger_has_a_next_step(): void
    {
        $user = User::factory()->create();
        $tag = Tag::factory()->for($user)->create();
        $list = MailList::factory()->for($user)->create();
        $workflow = self::workflowWithTriggers(1);
        $workflow['nodes'][] = self::node('trigger-tag', 'trigger', ['trigger_type' => 'tag_added', 'value' => $tag->id]);
        $workflow['nodes'][] = self::node('trigger-list', 'trigger', ['trigger_type' => 'contact_added_to_list', 'value' => $list->id]);
        $workflow['nodes'][] = self::node('action-tag', 'action', ['action_type' => 'unsubscribe_contact']);
        $workflow['nodes'][] = self::node('action-list', 'action', ['action_type' => 'unsubscribe_contact']);
        $workflow['edges'][] = self::edge('trigger-tag', 'action-tag');
        $workflow['edges'][] = self::edge('trigger-list', 'action-list');
        $automation = VisualAutomation::factory()->for($user)->create(['workflow' => $workflow]);

        $this->activate($automation)->assertSessionHasNoErrors();

        $this->assertSame('live', $automation->fresh()->status);
    }

    public function test_the_trigger_of_each_entry_point_must_reference_a_record_of_the_account(): void
    {
        $user = User::factory()->create();
        $otherTag = Tag::factory()->create();
        $workflow = self::workflowWithTriggers(1);
        $workflow['nodes'][] = self::node('trigger-tag', 'trigger', ['trigger_type' => 'tag_added', 'value' => $otherTag->id]);
        $workflow['nodes'][] = self::node('action-tag', 'action', ['action_type' => 'unsubscribe_contact']);
        $workflow['edges'][] = self::edge('trigger-tag', 'action-tag');

        $this->store($user, $workflow)
            ->assertSessionHasErrors(['workflow.nodes' => 'One or more selected tags are deleted or do not belong to your account.']);
    }
}

<?php

namespace Tests\Feature;

use App\Actions\UpdateVisualAutomation;
use App\Enums\UserRole;
use App\Models\Contact;
use App\Models\MailList;
use App\Models\Sequence;
use App\Models\Tag;
use App\Models\Topic;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Models\VisualAutomationEnrollment;
use App\Services\VisualAutomationStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The save and the activation of a visual automation check the graph, the
 * values and the records of the workflow with the same rules.
 */
class VisualAutomationValidationTest extends TestCase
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
    private static function edge(string $id, string $source, string $target, ?string $handle = null): array
    {
        return ['id' => $id, 'source' => $source, 'target' => $target, 'sourceHandle' => $handle];
    }

    /**
     * @return array<string, mixed>
     */
    private function linearWorkflow(int $listId, int $tagId): array
    {
        return [
            'nodes' => [
                self::node('trigger-1', 'trigger', ['trigger_type' => 'contact_added_to_list', 'value' => $listId]),
                self::node('action-1', 'action', ['action_type' => 'add_tag', 'value' => $tagId]),
            ],
            'edges' => [self::edge('edge-1', 'trigger-1', 'action-1')],
        ];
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

    /**
     * A trigger, two actions on the tag and the given edges.
     *
     * @param  list<array<string, mixed>>  $edges
     */
    private function storeWithEdges(array $edges): TestResponse
    {
        $user = User::factory()->create();
        $list = MailList::factory()->for($user)->create();
        $tag = Tag::factory()->for($user)->create();

        return $this->store($user, [
            'nodes' => [
                self::node('trigger-1', 'trigger', ['trigger_type' => 'contact_added_to_list', 'value' => $list->id]),
                self::node('action-1', 'action', ['action_type' => 'add_tag', 'value' => $tag->id]),
                self::node('action-2', 'action', ['action_type' => 'remove_tag', 'value' => $tag->id]),
            ],
            'edges' => $edges,
        ]);
    }

    private function activate(VisualAutomation $automation): TestResponse
    {
        return $this->actingAs($automation->user)
            ->from(route('visual-automations.show', $automation))
            ->patch(route('visual-automations.status.update', $automation), ['status' => 'live']);
    }

    // The save of a live automation (VA-01).

    public function test_update_of_a_live_automation_is_refused(): void
    {
        $user = User::factory()->create();
        $list = MailList::factory()->for($user)->create();
        $tag = Tag::factory()->for($user)->create();
        $otherTag = Tag::factory()->for($user)->create();
        $automation = VisualAutomation::factory()->for($user)->live()->create([
            'name' => 'Live flow',
            'workflow' => $this->linearWorkflow($list->id, $tag->id),
        ]);

        $response = $this->actingAs($user)
            ->from(route('visual-automations.show', $automation))
            ->put(route('visual-automations.update', $automation), [
                'name' => 'Changed while live',
                'workflow' => $this->linearWorkflow($list->id, $otherTag->id),
            ]);

        $response->assertSessionHasErrors(['workflow' => UpdateVisualAutomation::LIVE_MESSAGE]);
        $automation->refresh();
        $this->assertSame('Live flow', $automation->name);
        $this->assertSame($tag->id, $automation->workflow['nodes'][1]['data']['value']);
    }

    public function test_a_draft_can_remove_a_node_that_holds_contacts(): void
    {
        $user = User::factory()->create();
        $list = MailList::factory()->for($user)->create();
        $tag = Tag::factory()->for($user)->create();
        $automation = VisualAutomation::factory()->for($user)->create([
            'workflow' => $this->linearWorkflow($list->id, $tag->id),
        ]);
        $enrollment = VisualAutomationEnrollment::query()->create([
            'visual_automation_id' => $automation->id,
            'contact_id' => Contact::factory()->for($user)->create()->id,
            'status' => 'active',
        ]);
        $enrollment->steps()->create(['node_id' => 'action-1', 'status' => 'pending']);

        $this->actingAs($user)
            ->put(route('visual-automations.update', $automation), [
                'name' => 'Edited',
                'workflow' => [
                    'nodes' => [self::node('trigger-1', 'trigger', ['trigger_type' => 'contact_added_to_list', 'value' => $list->id])],
                    'edges' => [],
                ],
            ])
            ->assertSessionHasNoErrors();

        $this->assertCount(1, $automation->fresh()->workflow['nodes']);
    }

    // The shape of the graph (VA-03).

    /**
     * @return array<string, array{0: list<array<string, mixed>>, 1: string}>
     */
    public static function invalidGraphs(): array
    {
        return [
            'self loop' => [[
                self::edge('e1', 'trigger-1', 'action-1'),
                self::edge('e2', 'action-1', 'action-1'),
            ], 'workflow.edges.1.target'],
            'two node cycle' => [[
                self::edge('e1', 'trigger-1', 'action-1'),
                self::edge('e2', 'action-1', 'action-2'),
                self::edge('e3', 'action-2', 'action-1'),
            ], 'workflow.edges.2.target'],
            'cycle that the trigger does not reach' => [[
                self::edge('e1', 'action-1', 'action-2'),
                self::edge('e2', 'action-2', 'action-1'),
            ], 'workflow.edges'],
            'edge back into the trigger' => [[
                self::edge('e1', 'trigger-1', 'action-1'),
                self::edge('e2', 'action-1', 'trigger-1'),
            ], 'workflow.edges.1.target'],
            'join of two paths' => [[
                self::edge('e1', 'trigger-1', 'action-1'),
                self::edge('e2', 'trigger-1', 'action-2'),
                self::edge('e3', 'action-1', 'action-2'),
            ], 'workflow.edges.2.target'],
            'same edge two times' => [[
                self::edge('e1', 'trigger-1', 'action-1'),
                self::edge('e2', 'trigger-1', 'action-1'),
            ], 'workflow.edges.1'],
            'branch handle on an action' => [[
                self::edge('e1', 'trigger-1', 'action-1'),
                self::edge('e2', 'action-1', 'action-2', 'yes'),
            ], 'workflow.edges.1.sourceHandle'],
            'same edge id two times' => [[
                self::edge('e1', 'trigger-1', 'action-1'),
                self::edge('e1', 'action-1', 'action-2'),
            ], 'workflow.edges.1.id'],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $edges
     */
    #[DataProvider('invalidGraphs')]
    public function test_store_rejects_an_invalid_graph(array $edges, string $errorKey): void
    {
        $this->storeWithEdges($edges)->assertSessionHasErrors($errorKey);

        $this->assertDatabaseCount('visual_automations', 0);
    }

    public function test_store_accepts_a_fan_out_from_the_trigger(): void
    {
        $this->storeWithEdges([
            self::edge('e1', 'trigger-1', 'action-1'),
            self::edge('e2', 'trigger-1', 'action-2'),
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseCount('visual_automations', 1);
    }

    public function test_store_rejects_duplicate_node_ids(): void
    {
        $user = User::factory()->create();
        $list = MailList::factory()->for($user)->create();
        $tag = Tag::factory()->for($user)->create();

        $response = $this->store($user, [
            'nodes' => [
                self::node('trigger-1', 'trigger', ['trigger_type' => 'contact_added_to_list', 'value' => $list->id]),
                self::node('action-1', 'action', ['action_type' => 'add_tag', 'value' => $tag->id]),
                self::node('action-1', 'action', ['action_type' => 'remove_tag', 'value' => $tag->id]),
            ],
            'edges' => [self::edge('e1', 'trigger-1', 'action-1')],
        ]);

        $response->assertSessionHasErrors('workflow.nodes.2.id');
        $this->assertDatabaseCount('visual_automations', 0);
    }

    public function test_store_rejects_a_node_id_longer_than_the_step_column(): void
    {
        $user = User::factory()->create();
        $list = MailList::factory()->for($user)->create();
        $tag = Tag::factory()->for($user)->create();
        $longId = str_repeat('a', 256);

        $response = $this->store($user, [
            'nodes' => [
                self::node('trigger-1', 'trigger', ['trigger_type' => 'contact_added_to_list', 'value' => $list->id]),
                self::node($longId, 'action', ['action_type' => 'add_tag', 'value' => $tag->id]),
            ],
            'edges' => [self::edge('e1', 'trigger-1', $longId)],
        ]);

        $response->assertSessionHasErrors('workflow.nodes.1.id');
    }

    /**
     * @return array<string, array{0: ?string}>
     */
    public static function badConditionHandles(): array
    {
        return [
            'no handle' => [null],
            'unknown handle' => ['maybe'],
        ];
    }

    #[DataProvider('badConditionHandles')]
    public function test_store_rejects_a_condition_edge_without_a_yes_or_no_handle(?string $handle): void
    {
        $user = User::factory()->create();
        $list = MailList::factory()->for($user)->create();
        $tag = Tag::factory()->for($user)->create();

        $response = $this->store($user, [
            'nodes' => [
                self::node('trigger-1', 'trigger', ['trigger_type' => 'contact_added_to_list', 'value' => $list->id]),
                self::node('cond-1', 'condition', ['condition_type' => 'has_tag', 'value' => $tag->id]),
                self::node('action-1', 'action', ['action_type' => 'add_tag', 'value' => $tag->id]),
            ],
            'edges' => [
                self::edge('e1', 'trigger-1', 'cond-1'),
                self::edge('e2', 'cond-1', 'action-1', $handle),
            ],
        ]);

        $response->assertSessionHasErrors('workflow.edges.1.sourceHandle');
        $this->assertDatabaseCount('visual_automations', 0);
    }

    // The values of the nodes (VA-04).

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function nodesThatNeedAValue(): array
    {
        return [
            'add_tag' => ['action', 'action_type', 'add_tag'],
            'remove_tag' => ['action', 'action_type', 'remove_tag'],
            'add_list' => ['action', 'action_type', 'add_list'],
            'remove_list' => ['action', 'action_type', 'remove_list'],
            'add_sequence' => ['action', 'action_type', 'add_sequence'],
            'has_tag' => ['condition', 'condition_type', 'has_tag'],
            'not_has_tag' => ['condition', 'condition_type', 'not_has_tag'],
            'in_list' => ['condition', 'condition_type', 'in_list'],
            'not_in_list' => ['condition', 'condition_type', 'not_in_list'],
            'subscribed_to_topic' => ['condition', 'condition_type', 'subscribed_to_topic'],
            'not_subscribed_to_topic' => ['condition', 'condition_type', 'not_subscribed_to_topic'],
            'in_sequence' => ['condition', 'condition_type', 'in_sequence'],
            'not_in_sequence' => ['condition', 'condition_type', 'not_in_sequence'],
        ];
    }

    #[DataProvider('nodesThatNeedAValue')]
    public function test_store_rejects_an_action_or_condition_without_a_value(string $type, string $key, string $kind): void
    {
        $user = User::factory()->create();
        $list = MailList::factory()->for($user)->create();

        $response = $this->store($user, [
            'nodes' => [
                self::node('trigger-1', 'trigger', ['trigger_type' => 'contact_added_to_list', 'value' => $list->id]),
                self::node('node-1', $type, [$key => $kind, 'value' => null]),
            ],
            'edges' => [self::edge('e1', 'trigger-1', 'node-1')],
        ]);

        $response->assertSessionHasErrors('workflow.nodes.1.data.value');
        $this->assertDatabaseCount('visual_automations', 0);
    }

    public function test_store_accepts_an_unsubscribe_action_and_a_trigger_without_a_value(): void
    {
        $user = User::factory()->create();

        $response = $this->store($user, [
            'nodes' => [
                self::node('trigger-1', 'trigger', ['trigger_type' => 'tag_added', 'value' => null]),
                self::node('action-1', 'action', ['action_type' => 'unsubscribe_contact', 'value' => null]),
            ],
            'edges' => [self::edge('e1', 'trigger-1', 'action-1')],
        ]);

        $response->assertSessionHasNoErrors();
        $this->assertDatabaseCount('visual_automations', 1);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function nodesWithoutAKind(): array
    {
        return [
            'action' => ['action', 'action_type'],
            'condition' => ['condition', 'condition_type'],
        ];
    }

    #[DataProvider('nodesWithoutAKind')]
    public function test_store_requires_the_type_key_of_each_node_type(string $type, string $key): void
    {
        $response = $this->store(User::factory()->create(), [
            'nodes' => [
                self::node('trigger-1', 'trigger', ['trigger_type' => 'tag_added']),
                self::node('node-1', $type, ['value' => 1]),
            ],
            'edges' => [],
        ]);

        $response->assertSessionHasErrors("workflow.nodes.1.data.{$key}");
    }

    public function test_store_requires_the_trigger_type(): void
    {
        $response = $this->store(User::factory()->create(), [
            'nodes' => [self::node('trigger-1', 'trigger', ['value' => null])],
            'edges' => [],
        ]);

        $response->assertSessionHasErrors('workflow.nodes.0.data.trigger_type');
    }

    // A second type key on a node (VA-05).

    public function test_a_second_type_key_does_not_bypass_the_ownership_check(): void
    {
        $owner = User::factory()->create();
        $attacker = User::factory()->create();
        // The two ids must be equal. MySQL does not reset the auto-increment
        // values between tests, so the test sets the ids.
        $foreignTag = Tag::factory()->for($owner)->create(['id' => 900001]);
        $ownList = MailList::factory()->for($attacker)->create(['id' => 900001]);

        $response = $this->store($attacker, [
            'nodes' => [
                self::node('trigger-1', 'trigger', [
                    'trigger_type' => 'tag_added',
                    'action_type' => 'add_list',
                    'value' => $foreignTag->id,
                ]),
            ],
            'edges' => [],
        ]);

        $response->assertSessionHasErrors([
            'workflow.nodes.0.data.action_type',
            'workflow.nodes' => 'One or more selected tags are deleted or do not belong to your account.',
        ]);
        $this->assertDatabaseCount('visual_automations', 0);
    }

    public function test_other_client_topic_is_rejected(): void
    {
        $owner = User::factory()->create();
        $attacker = User::factory()->create();
        $ownList = MailList::factory()->for($attacker)->create();
        $foreignTopic = Topic::factory()->for($owner)->create();

        $response = $this->store($attacker, [
            'nodes' => [
                self::node('trigger-1', 'trigger', ['trigger_type' => 'contact_added_to_list', 'value' => $ownList->id]),
                self::node('cond-1', 'condition', ['condition_type' => 'subscribed_to_topic', 'value' => $foreignTopic->id]),
            ],
            'edges' => [self::edge('e1', 'trigger-1', 'cond-1', 'yes')],
        ]);

        $response->assertSessionHasErrors('workflow.nodes');
    }

    // A malformed workflow (VA-06).

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function malformedWorkflows(): array
    {
        return [
            'nodes is a string' => [['nodes' => 'x', 'edges' => []]],
            'edges is a string' => [['nodes' => [self::node('trigger-1', 'trigger')], 'edges' => 'x']],
            'a node is a string' => [['nodes' => ['x'], 'edges' => []]],
            'an edge is a string' => [['nodes' => [self::node('trigger-1', 'trigger')], 'edges' => ['x']]],
            'data is a string' => [['nodes' => [['id' => 'trigger-1', 'type' => 'trigger', 'data' => 'x']], 'edges' => []]],
            'the unit is a list' => [['nodes' => [self::node('delay-1', 'delay', ['duration' => 5, 'unit' => ['days']])], 'edges' => []]],
        ];
    }

    /**
     * @param  array<string, mixed>  $workflow
     */
    #[DataProvider('malformedWorkflows')]
    public function test_a_malformed_workflow_returns_a_validation_error_not_a_500(array $workflow): void
    {
        $response = $this->store(User::factory()->create(), $workflow);

        $response->assertStatus(302);
        $response->assertSessionHasErrors();
    }

    // The size of the workflow (VA-07, VA-11).

    public function test_store_rejects_a_workflow_with_too_many_nodes(): void
    {
        $user = User::factory()->create();
        $list = MailList::factory()->for($user)->create();

        $nodes = [self::node('trigger-1', 'trigger', ['trigger_type' => 'contact_added_to_list', 'value' => $list->id])];
        $edges = [];
        $previous = 'trigger-1';
        for ($i = 1; $i <= 200; $i++) {
            $nodes[] = self::node("delay-{$i}", 'delay', ['duration' => 1, 'unit' => 'minutes']);
            $edges[] = self::edge("e{$i}", $previous, "delay-{$i}");
            $previous = "delay-{$i}";
        }

        $response = $this->store($user, ['nodes' => $nodes, 'edges' => $edges]);

        $response->assertSessionHasErrors(['workflow.nodes' => 'A workflow can have at most 200 steps.']);
        $this->assertDatabaseCount('visual_automations', 0);
    }

    public function test_store_drops_keys_that_have_no_rule(): void
    {
        $user = User::factory()->create();
        $list = MailList::factory()->for($user)->create();

        $this->store($user, [
            'nodes' => [
                self::node('trigger-1', 'trigger', [
                    'trigger_type' => 'contact_added_to_list',
                    'value' => $list->id,
                    'junk' => str_repeat('x', 1000),
                ]),
            ],
            'edges' => [],
            'junk' => str_repeat('y', 1000),
        ])->assertSessionHasNoErrors();

        $automation = VisualAutomation::query()->sole();

        $this->assertArrayNotHasKey('junk', $automation->workflow);
        $this->assertArrayNotHasKey('junk', $automation->workflow['nodes'][0]['data']);
    }

    /**
     * @return array<string, array{0: int, 1: string, 2: bool}>
     */
    public static function delays(): array
    {
        return [
            '365 days' => [365, 'days', true],
            '366 days' => [366, 'days', false],
            '8760 hours' => [8760, 'hours', true],
            '8761 hours' => [8761, 'hours', false],
            '525600 minutes' => [525600, 'minutes', true],
            '525601 minutes' => [525601, 'minutes', false],
            '100000 days' => [100000, 'days', false],
        ];
    }

    #[DataProvider('delays')]
    public function test_a_delay_can_be_at_most_one_year(int $duration, string $unit, bool $valid): void
    {
        $user = User::factory()->create();
        $list = MailList::factory()->for($user)->create();

        $response = $this->store($user, [
            'nodes' => [
                self::node('trigger-1', 'trigger', ['trigger_type' => 'contact_added_to_list', 'value' => $list->id]),
                self::node('delay-1', 'delay', ['duration' => $duration, 'unit' => $unit]),
            ],
            'edges' => [self::edge('e1', 'trigger-1', 'delay-1')],
        ]);

        $valid
            ? $response->assertSessionHasNoErrors()
            : $response->assertSessionHasErrors('workflow.nodes.1.data.duration');
    }

    // The activation checks the stored workflow again (VA-08).

    public function test_activation_is_refused_when_a_referenced_tag_is_gone(): void
    {
        $user = User::factory()->create();
        $list = MailList::factory()->for($user)->create();
        $tag = Tag::factory()->for($user)->create();
        $automation = VisualAutomation::factory()->for($user)->create([
            'workflow' => $this->linearWorkflow($list->id, $tag->id),
        ]);
        $tag->delete();

        $this->activate($automation)
            ->assertSessionHasErrors(['status' => 'One or more selected tags are deleted or do not belong to your account.']);

        $this->assertSame('draft', $automation->fresh()->status);
    }

    public function test_activation_is_refused_when_the_trigger_has_no_next_step(): void
    {
        $user = User::factory()->create();
        $list = MailList::factory()->for($user)->create();
        $automation = VisualAutomation::factory()->for($user)->create([
            'workflow' => [
                'nodes' => [self::node('trigger-1', 'trigger', ['trigger_type' => 'contact_added_to_list', 'value' => $list->id])],
                'edges' => [],
            ],
        ]);

        $this->activate($automation)
            ->assertSessionHasErrors(['status' => VisualAutomationStatusService::NO_FIRST_STEP_MESSAGE]);

        $this->assertSame('draft', $automation->fresh()->status);
    }

    public function test_activation_is_refused_when_the_stored_graph_is_invalid(): void
    {
        $user = User::factory()->create();
        $list = MailList::factory()->for($user)->create();
        $tag = Tag::factory()->for($user)->create();
        $workflow = $this->linearWorkflow($list->id, $tag->id);
        $workflow['nodes'][] = self::node('cond-1', 'condition', ['condition_type' => 'has_tag', 'value' => $tag->id]);
        $workflow['edges'][] = self::edge('edge-2', 'action-1', 'cond-1');
        $workflow['edges'][] = self::edge('edge-3', 'cond-1', 'action-1');
        $automation = VisualAutomation::factory()->for($user)->create(['workflow' => $workflow]);

        $this->activate($automation)->assertSessionHasErrors('status');

        $this->assertSame('draft', $automation->fresh()->status);
    }

    public function test_activation_names_the_step_that_breaks_a_rule(): void
    {
        $user = User::factory()->create();
        $list = MailList::factory()->for($user)->create();
        $tag = Tag::factory()->for($user)->create();
        $workflow = $this->linearWorkflow($list->id, $tag->id);
        $workflow['nodes'][] = self::node('delay-1', 'delay', ['duration' => 1000, 'unit' => 'days']);
        $workflow['edges'][] = self::edge('edge-2', 'action-1', 'delay-1');
        $automation = VisualAutomation::factory()->for($user)->create(['workflow' => $workflow]);

        $this->activate($automation)->assertSessionHasErrors([
            'status' => 'Step 3 (Delay): A delay can be at most 365 days, 8760 hours or 525600 minutes.',
        ]);
    }

    public function test_activation_names_the_steps_of_a_broken_connection(): void
    {
        $user = User::factory()->create();
        $list = MailList::factory()->for($user)->create();
        $tag = Tag::factory()->for($user)->create();
        $workflow = $this->linearWorkflow($list->id, $tag->id);
        $workflow['edges'][] = self::edge('edge-2', 'action-1', 'trigger-1');
        $automation = VisualAutomation::factory()->for($user)->create(['workflow' => $workflow]);

        $this->activate($automation)->assertSessionHasErrors('status');

        $this->assertStringContainsString(
            'The connection from step 2 (Action) to step 1 (Trigger): A step cannot connect back to the trigger.',
            session('errors')->first('status'),
        );
    }

    public function test_activation_of_a_valid_workflow_succeeds(): void
    {
        $user = User::factory()->create();
        $list = MailList::factory()->for($user)->create();
        $tag = Tag::factory()->for($user)->create();
        $automation = VisualAutomation::factory()->for($user)->create([
            'workflow' => $this->linearWorkflow($list->id, $tag->id),
        ]);

        $this->activate($automation)->assertSessionHasNoErrors();

        $this->assertSame('live', $automation->fresh()->status);
    }

    // A draft can point to a draft sequence (VA-10).

    public function test_a_draft_automation_can_save_an_add_sequence_to_a_draft_sequence(): void
    {
        $user = User::factory()->create();
        $list = MailList::factory()->for($user)->create();
        $sequence = Sequence::factory()->for($user)->create(['status' => 'draft']);
        $automation = VisualAutomation::factory()->for($user)->create(['status' => 'draft']);
        $workflow = [
            'nodes' => [
                self::node('trigger-1', 'trigger', ['trigger_type' => 'contact_added_to_list', 'value' => $list->id]),
                self::node('action-1', 'action', ['action_type' => 'add_sequence', 'value' => $sequence->id]),
            ],
            'edges' => [self::edge('e1', 'trigger-1', 'action-1')],
        ];

        $this->actingAs($user)
            ->from(route('visual-automations.show', $automation))
            ->put(route('visual-automations.update', $automation), ['name' => 'Draft flow', 'workflow' => $workflow])
            ->assertSessionHasNoErrors();

        $this->activate($automation->fresh())->assertSessionHasErrors('status');
        $this->assertSame('draft', $automation->fresh()->status);
    }

    // Tenant isolation and roles.

    public function test_other_client_cannot_change_status(): void
    {
        $automation = VisualAutomation::factory()->for(User::factory()->create())->create(['status' => 'draft']);

        $this->actingAs(User::factory()->create())
            ->patch(route('visual-automations.status.update', $automation), ['status' => 'live'])
            ->assertNotFound();

        $this->assertSame('draft', $automation->fresh()->status);
    }

    public function test_viewer_cannot_change_status(): void
    {
        $admin = User::factory()->create();
        $viewer = User::factory()->create(['client_id' => $admin->client_id, 'role' => UserRole::Viewer->value]);
        $automation = VisualAutomation::factory()->for($admin)->create(['status' => 'draft']);

        $this->actingAs($viewer)
            ->patch(route('visual-automations.status.update', $automation), ['status' => 'live'])
            ->assertForbidden();

        $this->assertSame('draft', $automation->fresh()->status);
    }
}

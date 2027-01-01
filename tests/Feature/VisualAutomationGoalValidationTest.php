<?php

namespace Tests\Feature;

use App\Models\MailList;
use App\Models\Sequence;
use App\Models\Tag;
use App\Models\Topic;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Support\VisualAutomationGoalRules;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The save and activation rules of the goals and the exit conditions of a
 * visual automation.
 */
class VisualAutomationGoalValidationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Tag $tag;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->tag = Tag::factory()->for($this->user)->create();
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function workflowWith(array $extra): array
    {
        return [
            'nodes' => [
                ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => ['trigger_type' => 'api']],
                ['id' => 'action-1', 'type' => 'action', 'position' => ['x' => 0, 'y' => 200], 'data' => ['action_type' => 'add_tag', 'value' => $this->tag->id]],
            ],
            'edges' => [['id' => 'e1', 'source' => 'trigger-1', 'target' => 'action-1']],
            ...$extra,
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function store(array $extra): TestResponse
    {
        return $this->actingAs($this->user)
            ->from(route('visual-automations.create'))
            ->post(route('visual-automations.store'), ['name' => 'Flow', 'workflow' => $this->workflowWith($extra)]);
    }

    /**
     * Make one record of the rule type for the owner.
     */
    private function recordFor(string $type, User $owner): Model
    {
        return match ($type) {
            'has_tag' => Tag::factory()->for($owner)->create(),
            'in_list' => MailList::factory()->for($owner)->create(),
            'subscribed_to_topic' => Topic::factory()->for($owner)->create(['client_id' => $owner->client_id]),
            'in_sequence' => Sequence::factory()->for($owner)->create(),
        };
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function rulesOfEachType(): array
    {
        $cases = [];

        foreach (VisualAutomationGoalRules::KEYS as $key) {
            foreach (VisualAutomationGoalRules::TYPES as $type) {
                $cases["{$key} {$type}"] = [$key, $type];
            }
        }

        return $cases;
    }

    #[DataProvider('rulesOfEachType')]
    public function test_a_rule_of_each_type_saves_in_the_workflow(string $key, string $type): void
    {
        $record = $this->recordFor($type, $this->user);

        $this->store([$key => [['type' => $type, 'value' => $record->getKey()]]])
            ->assertSessionHasNoErrors();

        $workflow = VisualAutomation::query()->sole()->workflow;
        $this->assertSame([['type' => $type, 'value' => $record->getKey()]], $workflow[$key]);
    }

    #[DataProvider('rulesOfEachType')]
    public function test_a_rule_with_a_record_of_another_client_is_refused(string $key, string $type): void
    {
        $record = $this->recordFor($type, User::factory()->create());

        $this->store([$key => [['type' => $type, 'value' => $record->getKey()]]])
            ->assertSessionHasErrors("workflow.{$key}");

        $this->assertSame(0, VisualAutomation::query()->count());
    }

    public function test_a_rule_with_a_deleted_record_is_refused(): void
    {
        $tag = Tag::factory()->for($this->user)->create();
        $tag->delete();

        $this->store(['goals' => [['type' => 'has_tag', 'value' => $tag->id]]])
            ->assertSessionHasErrors(['workflow.goals' => 'One or more goals use a tag that is deleted or does not belong to your account.']);
    }

    public function test_a_rule_type_that_is_not_a_membership_check_is_refused(): void
    {
        $this->store(['exit_conditions' => [['type' => 'not_has_tag', 'value' => $this->tag->id]]])
            ->assertSessionHasErrors(['workflow.exit_conditions.0.type' => 'Select the type of each exit condition: has tag, in list, subscribed to topic or in sequence.']);
    }

    public function test_a_rule_with_no_value_is_refused(): void
    {
        $this->store(['goals' => [['type' => 'has_tag', 'value' => null]]])
            ->assertSessionHasErrors(['workflow.goals.0.value' => 'Select a tag, list, topic or sequence for each goal.']);
    }

    public function test_a_rule_with_another_key_is_refused(): void
    {
        $this->store(['goals' => [['type' => 'has_tag', 'value' => $this->tag->id, 'url' => 'https://example.com']]])
            ->assertSessionHasErrors(['workflow.goals.0' => 'Each goal has only a type and a value.']);
    }

    public function test_more_than_the_maximum_rules_are_refused(): void
    {
        $rules = array_fill(0, VisualAutomationGoalRules::MAX_RULES + 1, ['type' => 'has_tag', 'value' => $this->tag->id]);

        $this->store(['goals' => $rules])
            ->assertSessionHasErrors(['workflow.goals' => 'An automation can have at most 10 goals.']);
    }

    public function test_rules_that_are_not_a_list_are_refused(): void
    {
        $this->store(['exit_conditions' => 'has_tag'])
            ->assertSessionHasErrors('workflow.exit_conditions');
    }

    public function test_a_workflow_with_no_rules_still_saves(): void
    {
        $this->store(['goals' => [], 'exit_conditions' => null])->assertSessionHasNoErrors();

        $this->store([])->assertSessionHasNoErrors();

        $this->assertSame(2, VisualAutomation::query()->count());
    }

    public function test_the_activation_checks_the_stored_rules_again(): void
    {
        $foreignTag = Tag::factory()->for(User::factory()->create())->create();
        $automation = VisualAutomation::factory()->for($this->user)->create([
            'workflow' => $this->workflowWith(['goals' => [['type' => 'has_tag', 'value' => $foreignTag->id]]]),
        ]);

        $this->actingAs($this->user)
            ->from(route('visual-automations.show', $automation))
            ->patch(route('visual-automations.status.update', $automation), ['status' => VisualAutomation::STATUS_LIVE])
            ->assertSessionHasErrors();

        $this->assertSame(VisualAutomation::STATUS_DRAFT, $automation->fresh()->status);
    }
}

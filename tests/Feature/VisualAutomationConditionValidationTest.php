<?php

namespace Tests\Feature;

use App\Models\ContactAttribute;
use App\Models\MailList;
use App\Models\Segment;
use App\Models\Sequence;
use App\Models\Tag;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Support\AudienceUsage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The save and activation rules of the engagement, attribute, segment and
 * random split conditions.
 */
class VisualAutomationConditionValidationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private MailList $list;

    private Tag $tag;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->list = MailList::factory()->for($this->user)->create();
        $this->tag = Tag::factory()->for($this->user)->create();
    }

    /**
     * A trigger, the condition, and one action on each branch.
     *
     * @param  array<string, mixed>  $condition
     * @return array<string, mixed>
     */
    private function workflowWith(array $condition): array
    {
        $node = fn (string $id, string $type, array $data): array => ['id' => $id, 'type' => $type, 'position' => ['x' => 0, 'y' => 0], 'data' => $data];

        return [
            'nodes' => [
                $node('trigger-1', 'trigger', ['trigger_type' => 'contact_added_to_list', 'value' => $this->list->id]),
                $node('cond-1', 'condition', $condition),
                $node('yes-1', 'action', ['action_type' => 'add_tag', 'value' => $this->tag->id]),
                $node('no-1', 'action', ['action_type' => 'remove_tag', 'value' => $this->tag->id]),
            ],
            'edges' => [
                ['id' => 'e1', 'source' => 'trigger-1', 'target' => 'cond-1', 'sourceHandle' => null],
                ['id' => 'e2', 'source' => 'cond-1', 'target' => 'yes-1', 'sourceHandle' => 'yes'],
                ['id' => 'e3', 'source' => 'cond-1', 'target' => 'no-1', 'sourceHandle' => 'no'],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $condition
     */
    private function store(array $condition): TestResponse
    {
        return $this->actingAs($this->user)
            ->from(route('visual-automations.create'))
            ->post(route('visual-automations.store'), ['name' => 'Flow', 'workflow' => $this->workflowWith($condition)]);
    }

    private function segment(?User $owner = null): Segment
    {
        return Segment::factory()->create(['client_id' => ($owner ?? $this->user)->client_id]);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function engagementTypes(): array
    {
        return ['opened_email' => ['opened_email'], 'clicked_email' => ['clicked_email']];
    }

    #[DataProvider('engagementTypes')]
    public function test_an_engagement_condition_saves_with_and_without_a_sequence(string $type): void
    {
        $sequence = Sequence::factory()->for($this->user)->create();

        $this->store(['condition_type' => $type, 'days' => 1, 'value' => null])->assertSessionHasNoErrors();
        $this->store(['condition_type' => $type, 'days' => 365, 'value' => $sequence->id])->assertSessionHasNoErrors();

        $this->assertDatabaseCount('visual_automations', 2);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function badWindows(): array
    {
        return ['missing' => [null], 'zero' => [0], 'over a year' => [366], 'text' => ['week'], 'decimal' => [1.5]];
    }

    #[DataProvider('badWindows')]
    public function test_an_engagement_condition_needs_a_window_from_1_to_365_days(mixed $days): void
    {
        $this->store(['condition_type' => 'opened_email', 'days' => $days])
            ->assertSessionHasErrors('workflow.nodes.1.data.days');

        $this->assertDatabaseCount('visual_automations', 0);
    }

    public function test_an_engagement_condition_refuses_a_sequence_of_another_client(): void
    {
        $foreign = Sequence::factory()->for(User::factory()->create())->create();

        $this->store(['condition_type' => 'clicked_email', 'days' => 7, 'value' => $foreign->id])
            ->assertSessionHasErrors('workflow.nodes');

        $this->assertDatabaseCount('visual_automations', 0);
    }

    /**
     * @return array<string, array{0: string, 1: string|null}>
     */
    public static function validAttributeConditions(): array
    {
        return [
            'equals' => ['equals', 'pro'],
            'not_equals' => ['not_equals', 'pro'],
            'contains' => ['contains', 'pr'],
            'is_set' => ['is_set', null],
            'is_not_set' => ['is_not_set', null],
            'greater_than' => ['greater_than', '10'],
            'less_than' => ['less_than', '-2.5'],
        ];
    }

    #[DataProvider('validAttributeConditions')]
    public function test_an_attribute_condition_saves_each_operator(string $operator, ?string $value): void
    {
        $this->store(['condition_type' => 'attribute', 'attribute_key' => 'plan name', 'operator' => $operator, 'attribute_value' => $value])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('visual_automations', 1);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function badAttributeConditions(): array
    {
        return [
            'no key' => [['operator' => 'equals', 'attribute_value' => 'x'], 'attribute_key'],
            'blank key' => [['attribute_key' => '  ', 'operator' => 'equals', 'attribute_value' => 'x'], 'attribute_key'],
            'key with bad characters' => [['attribute_key' => 'plan<script>', 'operator' => 'equals', 'attribute_value' => 'x'], 'attribute_key'],
            'no operator' => [['attribute_key' => 'plan', 'attribute_value' => 'x'], 'operator'],
            'unknown operator' => [['attribute_key' => 'plan', 'operator' => 'near', 'attribute_value' => 'x'], 'operator'],
            'no value for equals' => [['attribute_key' => 'plan', 'operator' => 'equals'], 'attribute_value'],
            'empty value for contains' => [['attribute_key' => 'plan', 'operator' => 'contains', 'attribute_value' => ''], 'attribute_value'],
            'text for greater_than' => [['attribute_key' => 'plan', 'operator' => 'greater_than', 'attribute_value' => 'ten'], 'attribute_value'],
            'text for less_than' => [['attribute_key' => 'plan', 'operator' => 'less_than', 'attribute_value' => 'ten'], 'attribute_value'],
            'list value' => [['attribute_key' => 'plan', 'operator' => 'equals', 'attribute_value' => ['x']], 'attribute_value'],
        ];
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    #[DataProvider('badAttributeConditions')]
    public function test_an_attribute_condition_rejects_bad_fields(array $fields, string $field): void
    {
        $this->store(['condition_type' => 'attribute', ...$fields])
            ->assertSessionHasErrors("workflow.nodes.1.data.{$field}");

        $this->assertDatabaseCount('visual_automations', 0);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function segmentTypes(): array
    {
        return ['in_segment' => ['in_segment'], 'not_in_segment' => ['not_in_segment']];
    }

    #[DataProvider('segmentTypes')]
    public function test_a_segment_condition_saves_with_a_segment_of_the_account(string $type): void
    {
        $this->store(['condition_type' => $type, 'value' => $this->segment()->id])->assertSessionHasNoErrors();

        $this->assertDatabaseCount('visual_automations', 1);
    }

    #[DataProvider('segmentTypes')]
    public function test_a_segment_condition_needs_a_segment(string $type): void
    {
        $this->store(['condition_type' => $type, 'value' => null])
            ->assertSessionHasErrors('workflow.nodes.1.data.value');

        $this->assertDatabaseCount('visual_automations', 0);
    }

    #[DataProvider('segmentTypes')]
    public function test_a_segment_condition_refuses_a_segment_of_another_client(string $type): void
    {
        $foreign = $this->segment(User::factory()->create());

        $this->store(['condition_type' => $type, 'value' => $foreign->id])
            ->assertSessionHasErrors('workflow.nodes');

        $this->assertDatabaseCount('visual_automations', 0);
    }

    public function test_a_random_split_saves_1_and_99_percent(): void
    {
        $this->store(['condition_type' => 'random_split', 'percent' => 1])->assertSessionHasNoErrors();
        $this->store(['condition_type' => 'random_split', 'percent' => 99])->assertSessionHasNoErrors();

        $this->assertDatabaseCount('visual_automations', 2);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function badPercents(): array
    {
        return ['missing' => [null], 'zero' => [0], 'hundred' => [100], 'text' => ['half'], 'decimal' => [33.3]];
    }

    #[DataProvider('badPercents')]
    public function test_a_random_split_needs_a_percent_from_1_to_99(mixed $percent): void
    {
        $this->store(['condition_type' => 'random_split', 'percent' => $percent])
            ->assertSessionHasErrors('workflow.nodes.1.data.percent');

        $this->assertDatabaseCount('visual_automations', 0);
    }

    public function test_the_activation_checks_the_condition_fields_again(): void
    {
        $automation = VisualAutomation::factory()->for($this->user)->create([
            'workflow' => $this->workflowWith(['condition_type' => 'random_split', 'percent' => 150]),
        ]);

        $this->actingAs($this->user)
            ->from(route('visual-automations.show', $automation))
            ->patch(route('visual-automations.status.update', $automation), ['status' => 'live'])
            ->assertSessionHasErrors('status');

        $this->assertSame('draft', $automation->fresh()->status);
    }

    public function test_the_activation_accepts_the_new_conditions(): void
    {
        $automation = VisualAutomation::factory()->for($this->user)->create([
            'workflow' => $this->workflowWith(['condition_type' => 'in_segment', 'value' => $this->segment()->id]),
        ]);

        $this->actingAs($this->user)
            ->patch(route('visual-automations.status.update', $automation), ['status' => 'live'])
            ->assertSessionHasNoErrors();

        $this->assertSame('live', $automation->fresh()->status);
    }

    public function test_the_builder_lists_the_segments_and_attributes_of_the_account_only(): void
    {
        $active = Segment::factory()->create(['client_id' => $this->user->client_id, 'name' => 'Active buyers']);
        $archived = Segment::factory()->create(['client_id' => $this->user->client_id, 'name' => 'Old buyers', 'archived_at' => now()]);
        $stranger = User::factory()->create();
        Segment::factory()->create(['client_id' => $stranger->client_id, 'name' => 'Foreign segment']);
        ContactAttribute::query()->create(['client_id' => $this->user->client_id, 'user_id' => $this->user->id, 'name' => 'plan']);
        ContactAttribute::query()->create(['client_id' => $stranger->client_id, 'user_id' => $stranger->id, 'name' => 'foreign_key']);

        $this->actingAs($this->user)
            ->get(route('visual-automations.create'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('segments', [
                    ['id' => $active->id, 'name' => 'Active buyers', 'status' => 'active'],
                    ['id' => $archived->id, 'name' => 'Old buyers', 'status' => 'archived'],
                ])
                ->where('attributes', ['plan']));
    }

    public function test_audience_usage_finds_the_visual_automations_that_use_a_segment(): void
    {
        $this->actingAsTenant($this->user->client_id);
        $segment = $this->segment();
        $unused = $this->segment();
        $automation = VisualAutomation::factory()->for($this->user)->create([
            'name' => 'Uses segment',
            'workflow' => $this->workflowWith(['condition_type' => 'not_in_segment', 'value' => $segment->id]),
        ]);

        $usage = AudienceUsage::ofSegment($segment);

        $this->assertTrue(AudienceUsage::isInUse($usage));
        $this->assertSame([['id' => $automation->id, 'name' => 'Uses segment']], $usage['visual_automations']);
        $this->assertStringContainsString('visual automation "Uses segment"', AudienceUsage::describe($usage));
        $this->assertFalse(AudienceUsage::isInUse(AudienceUsage::ofSegment($unused)));
    }

    public function test_audience_usage_of_a_segment_ignores_another_client(): void
    {
        $stranger = User::factory()->create();
        $segment = $this->segment();
        $this->actingAsTenant($stranger->client_id);
        VisualAutomation::factory()->for($stranger)->create([
            'workflow' => $this->workflowWith(['condition_type' => 'in_segment', 'value' => $segment->id]),
        ]);

        $this->actingAsTenant($this->user->client_id);

        $this->assertFalse(AudienceUsage::isInUse(AudienceUsage::ofSegment($segment)));
    }
}

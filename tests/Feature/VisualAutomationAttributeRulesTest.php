<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\VisualAutomationWorkflowValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The set_attribute action and the attribute condition use the same
 * `attribute_key` and `attribute_value` fields. Each node type keeps its own
 * limits: the rules of one type do not change the rules of the other type.
 * The attribute_changed trigger uses `attribute_key` too. Other steps cannot
 * have an attribute name.
 */
class VisualAutomationAttributeRulesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $data
     */
    private function store(string $type, array $data): TestResponse
    {
        $step = ['id' => 'step-1', 'type' => $type, 'position' => ['x' => 0, 'y' => 200], 'data' => $data];

        if ($type === 'condition') {
            $step['data']['condition_type'] = 'attribute';
        } else {
            $step['data']['action_type'] = 'set_attribute';
        }

        return $this->actingAs(User::factory()->create())
            ->from(route('visual-automations.create'))
            ->post(route('visual-automations.store'), ['name' => 'Flow', 'workflow' => [
                'nodes' => [
                    ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => ['trigger_type' => 'tag_added']],
                    $step,
                ],
                'edges' => [['id' => 'edge-1', 'source' => 'trigger-1', 'target' => 'step-1']],
            ]]);
    }

    public function test_a_condition_accepts_a_value_of_1000_characters(): void
    {
        $this->store('condition', ['attribute_key' => 'plan', 'operator' => 'equals', 'attribute_value' => str_repeat('v', 1000)])
            ->assertSessionHasNoErrors();
    }

    public function test_a_condition_rejects_a_value_of_1001_characters(): void
    {
        $this->store('condition', ['attribute_key' => 'plan', 'operator' => 'equals', 'attribute_value' => str_repeat('v', 1001)])
            ->assertSessionHasErrors('workflow.nodes.1.data.attribute_value');
    }

    public function test_a_set_attribute_action_accepts_a_value_of_255_characters(): void
    {
        $this->store('action', ['attribute_key' => 'plan', 'attribute_value' => str_repeat('v', 255)])
            ->assertSessionHasNoErrors();
    }

    public function test_a_set_attribute_action_keeps_its_limit_of_255_characters(): void
    {
        $this->store('action', ['attribute_key' => 'plan', 'attribute_value' => str_repeat('v', 1000)])
            ->assertSessionHasErrors(['workflow.nodes.1.data.attribute_value' => 'Enter a value of at most 255 characters.']);
    }

    public function test_only_a_condition_limits_the_characters_of_the_name(): void
    {
        $this->store('action', ['attribute_key' => 'plan!', 'attribute_value' => 'pro'])
            ->assertSessionHasNoErrors();

        $this->store('condition', ['attribute_key' => 'plan!', 'operator' => 'equals', 'attribute_value' => 'pro'])
            ->assertSessionHasErrors('workflow.nodes.1.data.attribute_key');
    }

    public function test_an_attribute_trigger_accepts_any_name_of_at_most_255_characters(): void
    {
        $this->storeTrigger(['trigger_type' => 'attribute_changed', 'attribute_key' => 'plan!'])
            ->assertSessionHasNoErrors();

        $this->storeTrigger(['trigger_type' => 'attribute_changed', 'attribute_key' => str_repeat('k', 255)])
            ->assertSessionHasNoErrors();

        $this->storeTrigger(['trigger_type' => 'attribute_changed', 'attribute_key' => str_repeat('k', 256)])
            ->assertSessionHasErrors('workflow.nodes.0.data.attribute_key');
    }

    public function test_an_attribute_trigger_without_a_name_starts_for_each_attribute(): void
    {
        $this->storeTrigger(['trigger_type' => 'attribute_changed', 'attribute_key' => null])
            ->assertSessionHasNoErrors();
    }

    public function test_only_the_attribute_steps_can_have_an_attribute_name(): void
    {
        $this->storeTrigger(['trigger_type' => 'tag_added', 'attribute_key' => 'plan'])
            ->assertSessionHasErrors(['workflow.nodes.0.data.attribute_key' => VisualAutomationWorkflowValidator::ATTRIBUTE_KEY_OWNER_MESSAGE]);

        $this->store('condition', ['attribute_key' => 'plan', 'operator' => 'equals', 'attribute_value' => 'pro'])
            ->assertSessionHasNoErrors();

        $this->store('action', ['attribute_key' => 'plan', 'attribute_value' => 'pro'])
            ->assertSessionHasNoErrors();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function storeTrigger(array $data): TestResponse
    {
        return $this->actingAs(User::factory()->create())
            ->from(route('visual-automations.create'))
            ->post(route('visual-automations.store'), ['name' => 'Flow', 'workflow' => [
                'nodes' => [
                    ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => $data],
                    ['id' => 'step-1', 'type' => 'action', 'position' => ['x' => 0, 'y' => 200], 'data' => ['action_type' => 'unsubscribe_contact']],
                ],
                'edges' => [['id' => 'edge-1', 'source' => 'trigger-1', 'target' => 'step-1']],
            ]]);
    }

    public function test_only_a_set_attribute_action_refuses_a_reserved_name(): void
    {
        $this->store('action', ['attribute_key' => 'email', 'attribute_value' => 'x'])
            ->assertSessionHasErrors('workflow.nodes.1.data.attribute_key');

        $this->store('condition', ['attribute_key' => 'email', 'operator' => 'equals', 'attribute_value' => 'x'])
            ->assertSessionHasNoErrors();
    }
}

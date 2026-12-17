<?php

namespace Tests\Feature\Api;

use App\Models\Automation;
use App\Models\Tag;
use App\Models\User;
use App\Models\VisualAutomation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * An automation keeps the id of a tag. After a delete of the tag, each run
 * of the automation fails, so the API refuses the delete.
 */
class TagDeleteGuardTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Tag $tag;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->tag = Tag::factory()->for($this->user)->create(['name' => 'VIP']);
        Sanctum::actingAs($this->user, ['*']);
    }

    private function destroy(): TestResponse
    {
        return $this->deleteJson("/api/v1/tags/{$this->tag->id}");
    }

    private function assertDestroyIsBlockedBy(string $label): void
    {
        $response = $this->destroy();

        $response->assertUnprocessable()->assertJsonValidationErrors('tag');
        $this->assertStringContainsString($label, $response->json('errors.tag.0'));
        $this->assertModelExists($this->tag);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function automationConditions(): array
    {
        return [
            'tag added' => ['tag_added'],
            'tag removed' => ['removed_tag'],
        ];
    }

    #[DataProvider('automationConditions')]
    public function test_destroy_is_blocked_while_an_automation_starts_from_the_tag(string $condition): void
    {
        Automation::factory()->for($this->user)->paused()->create([
            'name' => 'Welcome VIPs',
            'condition' => ['type' => $condition, 'value' => $this->tag->id],
            'actions' => [['type' => 'add_list', 'value' => 999]],
        ]);

        $this->assertDestroyIsBlockedBy('automation "Welcome VIPs"');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function automationActions(): array
    {
        return [
            'add tag' => ['add_tag'],
            'remove tag' => ['remove_tag'],
        ];
    }

    #[DataProvider('automationActions')]
    public function test_destroy_is_blocked_while_an_automation_action_uses_the_tag(string $action): void
    {
        Automation::factory()->for($this->user)->create([
            'name' => 'Label buyers',
            'condition' => ['type' => 'contact_added_to_list', 'value' => 999],
            'actions' => [['type' => $action, 'value' => $this->tag->id]],
        ]);

        $this->assertDestroyIsBlockedBy('automation "Label buyers"');
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function visualNodes(): array
    {
        return [
            'tag added trigger' => ['trigger', 'tag_added'],
            'tag removed trigger' => ['trigger', 'removed_tag'],
            'add tag action' => ['action', 'add_tag'],
            'remove tag action' => ['action', 'remove_tag'],
            'has tag condition' => ['condition', 'has_tag'],
            'does not have tag condition' => ['condition', 'not_has_tag'],
        ];
    }

    #[DataProvider('visualNodes')]
    public function test_destroy_is_blocked_while_a_visual_automation_node_uses_the_tag(string $type, string $kind): void
    {
        VisualAutomation::factory()->for($this->user)->create([
            'name' => 'Branch on VIP',
            'workflow' => [
                'nodes' => [
                    ['id' => 'node-1', 'type' => $type, 'position' => ['x' => 0, 'y' => 0], 'data' => ["{$type}_type" => $kind, 'value' => $this->tag->id]],
                ],
                'edges' => [],
            ],
        ]);

        $this->assertDestroyIsBlockedBy('visual automation "Branch on VIP"');
    }

    public function test_a_type_key_of_another_node_type_does_not_count_as_a_use(): void
    {
        VisualAutomation::factory()->for($this->user)->create([
            'workflow' => [
                'nodes' => [
                    ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => [
                        'trigger_type' => 'contact_added_to_list',
                        'action_type' => 'add_tag',
                        'value' => $this->tag->id,
                    ]],
                ],
                'edges' => [],
            ],
        ]);

        $this->destroy()->assertNoContent();

        $this->assertModelMissing($this->tag);
    }

    public function test_destroy_is_allowed_when_automations_use_other_tags_or_any_tag(): void
    {
        $otherTag = Tag::factory()->for($this->user)->create();
        Automation::factory()->for($this->user)->create([
            'condition' => ['type' => 'removed_tag', 'value' => $otherTag->id],
            'actions' => [['type' => 'add_list', 'value' => $this->tag->id]],
        ]);
        VisualAutomation::factory()->for($this->user)->live()->create([
            'workflow' => [
                'nodes' => [
                    ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => ['trigger_type' => 'removed_tag', 'value' => null]],
                ],
                'edges' => [],
            ],
        ]);

        $this->destroy()->assertNoContent();

        $this->assertModelMissing($this->tag);
    }

    public function test_automations_of_another_client_do_not_block_the_destroy(): void
    {
        Automation::factory()->for(User::factory()->create())->create([
            'condition' => ['type' => 'tag_added', 'value' => $this->tag->id],
        ]);

        $this->destroy()->assertNoContent();
    }
}

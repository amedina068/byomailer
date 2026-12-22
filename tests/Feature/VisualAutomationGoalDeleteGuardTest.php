<?php

namespace Tests\Feature;

use App\Models\MailList;
use App\Models\Tag;
use App\Models\Topic;
use App\Models\User;
use App\Models\VisualAutomation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A goal or an exit condition keeps the id of a tag, a list or a topic. The
 * delete of that record is refused, like the delete of a record that a node
 * uses.
 */
class VisualAutomationGoalDeleteGuardTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Tag $tag;

    private MailList $list;

    private Topic $topic;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->tag = Tag::factory()->for($this->user)->create();
        $this->list = MailList::factory()->for($this->user)->create();
        $this->topic = Topic::factory()->for($this->user)->create(['client_id' => $this->user->client_id, 'list_id' => $this->list->id]);
        Sanctum::actingAs($this->user, ['*']);
    }

    /**
     * @param  array{type: string, value: int}  $rule
     */
    private function automationWith(string $key, array $rule, ?User $owner = null): VisualAutomation
    {
        return VisualAutomation::factory()->for($owner ?? $this->user)->create([
            'name' => 'Rule user',
            'workflow' => [
                'nodes' => [['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => ['trigger_type' => 'api']]],
                'edges' => [],
                $key => [$rule],
            ],
        ]);
    }

    private function assertRefused(TestResponse $response, string $field): void
    {
        $response->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertStringContainsString('visual automation "Rule user"', $response->json("errors.{$field}.0"));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function keys(): array
    {
        return ['goal' => ['goals'], 'exit condition' => ['exit_conditions']];
    }

    #[DataProvider('keys')]
    public function test_a_tag_that_a_rule_uses_cannot_be_deleted(string $key): void
    {
        $this->automationWith($key, ['type' => 'has_tag', 'value' => $this->tag->id]);

        $this->assertRefused($this->deleteJson("/api/v1/tags/{$this->tag->id}"), 'tag');
        $this->assertModelExists($this->tag);
    }

    #[DataProvider('keys')]
    public function test_a_list_that_a_rule_uses_cannot_be_deleted(string $key): void
    {
        $this->automationWith($key, ['type' => 'in_list', 'value' => $this->list->id]);

        $this->assertRefused($this->deleteJson("/api/v1/lists/{$this->list->id}"), 'list');
        $this->assertModelExists($this->list);
    }

    #[DataProvider('keys')]
    public function test_a_topic_that_a_rule_uses_cannot_be_deleted_with_its_list_or_alone(string $key): void
    {
        $this->automationWith($key, ['type' => 'subscribed_to_topic', 'value' => $this->topic->id]);

        $this->assertRefused($this->deleteJson("/api/v1/lists/{$this->list->id}/topics/{$this->topic->id}"), 'topic');
        $this->assertRefused($this->deleteJson("/api/v1/lists/{$this->list->id}"), 'list');
        $this->assertModelExists($this->topic);
    }

    public function test_a_rule_of_another_client_does_not_block_the_delete(): void
    {
        $this->automationWith('goals', ['type' => 'has_tag', 'value' => $this->tag->id], User::factory()->create());

        $this->deleteJson("/api/v1/tags/{$this->tag->id}")->assertNoContent();
        $this->assertModelMissing($this->tag);
    }
}

<?php

namespace Tests\Feature\Api;

use App\Enums\SequenceStatus;
use App\Enums\UserRole;
use App\Models\MailList;
use App\Models\Project;
use App\Models\Sequence;
use App\Models\Tag;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Models\VisualAutomationEnrollment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VisualAutomationApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_lists_the_automations_of_the_client_with_counts_and_cursor_meta(): void
    {
        $user = $this->actingUser();
        $automation = VisualAutomation::factory()->for($user)->live()->create(['name' => 'Welcome flow']);
        VisualAutomation::factory()->for($user)->create(['name' => 'Draft flow']);
        VisualAutomation::factory()->create(['name' => 'Foreign flow']);
        VisualAutomationEnrollment::factory()->for($automation)->create();
        VisualAutomationEnrollment::factory()->for($automation)->completed()->create();

        $response = $this->getJson('/api/v1/visual-automations')->assertOk();

        $response->assertJsonCount(2, 'data')
            ->assertJsonMissing(['name' => 'Foreign flow'])
            ->assertJsonPath('data.1.id', $automation->id)
            ->assertJsonPath('data.1.enrollments_count', 2)
            ->assertJsonPath('data.1.active_enrollments_count', 1)
            ->assertJsonStructure([
                'data' => [['id', 'name', 'status', 'workflow', 'enrollments_count', 'active_enrollments_count', 'project_ids', 'created_at', 'updated_at']],
                'meta' => ['path', 'per_page', 'next_cursor', 'prev_cursor'],
            ]);

        $this->getJson('/api/v1/visual-automations?status=live')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Welcome flow');
    }

    public function test_index_pages_with_the_cursor(): void
    {
        $user = $this->actingUser();
        VisualAutomation::factory()->for($user)->count(3)->create();

        $first = $this->getJson('/api/v1/visual-automations?per_page=2')->assertOk()->assertJsonCount(2, 'data');
        $cursor = $first->json('meta.next_cursor');
        $this->assertNotNull($cursor);

        $second = $this->getJson('/api/v1/visual-automations?per_page=2&cursor='.$cursor)->assertOk()->assertJsonCount(1, 'data');

        $this->assertEmpty(array_intersect(
            collect($first->json('data'))->pluck('id')->all(),
            collect($second->json('data'))->pluck('id')->all(),
        ));
        $this->assertNull($second->json('meta.next_cursor'));
    }

    public function test_index_rejects_an_unknown_status(): void
    {
        $this->actingUser();

        $this->getJson('/api/v1/visual-automations?status=paused')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');
    }

    public function test_show_returns_the_workflow_and_hides_another_client(): void
    {
        $user = $this->actingUser();
        $automation = VisualAutomation::factory()->for($user)->create();
        $foreign = VisualAutomation::factory()->create();

        $this->getJson("/api/v1/visual-automations/{$automation->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $automation->id)
            ->assertJsonPath('data.workflow.nodes.0.id', 'trigger-1');

        $this->getJson("/api/v1/visual-automations/{$foreign->id}")
            ->assertNotFound()
            ->assertJsonPath('message', "No visual automation with ID {$foreign->id} exists in this account.");
    }

    public function test_store_creates_a_draft_in_the_client_with_projects(): void
    {
        $user = $this->actingUser();
        $list = MailList::factory()->for($user)->create();
        $tag = Tag::factory()->for($user)->create();
        $project = Project::factory()->create(['client_id' => $user->client_id, 'user_id' => $user->id]);

        $response = $this->postJson('/api/v1/visual-automations', [
            'name' => 'Tag new readers',
            'workflow' => $this->workflow($list->id, $tag->id),
            'project_ids' => [$project->id],
            'status' => 'live',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.name', 'Tag new readers')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.enrollments_count', 0)
            ->assertJsonPath('data.project_ids', [$project->id]);

        $automation = VisualAutomation::query()->sole();
        $this->assertSame($user->client_id, $automation->client_id);
        $this->assertSame($user->id, $automation->user_id);
        $this->assertSame(VisualAutomation::STATUS_DRAFT, $automation->status);
    }

    public function test_store_returns_validation_errors_by_field(): void
    {
        $user = $this->actingUser();
        $list = MailList::factory()->for($user)->create();
        $foreignTag = Tag::factory()->create();
        $workflow = $this->workflow($list->id, $foreignTag->id);
        $workflow['nodes'][1]['data']['action_type'] = 'send_fax';

        $this->postJson('/api/v1/visual-automations', ['workflow' => $workflow])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'workflow.nodes.1.data.action_type']);

        $this->postJson('/api/v1/visual-automations', ['name' => 'Foreign tag', 'workflow' => $this->workflow($list->id, $foreignTag->id)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['workflow.nodes' => 'One or more selected tags are deleted or do not belong to your account.']);

        $this->assertSame(0, VisualAutomation::query()->count());
    }

    public function test_update_changes_only_the_sent_fields_of_a_draft(): void
    {
        $user = $this->actingUser();
        $list = MailList::factory()->for($user)->create();
        $tag = Tag::factory()->for($user)->create();
        $automation = VisualAutomation::factory()->for($user)->create([
            'name' => 'Old name',
            'workflow' => $this->workflow($list->id, $tag->id),
        ]);

        $this->patchJson("/api/v1/visual-automations/{$automation->id}", ['name' => 'New name'])
            ->assertOk()
            ->assertJsonPath('data.name', 'New name')
            ->assertJsonPath('data.workflow.nodes.1.id', 'action-1');

        $workflow = $this->workflow($list->id, $tag->id);
        $workflow['nodes'][1]['data'] = ['action_type' => 'unsubscribe_contact'];

        $this->patchJson("/api/v1/visual-automations/{$automation->id}", ['workflow' => $workflow])
            ->assertOk()
            ->assertJsonPath('data.name', 'New name')
            ->assertJsonPath('data.workflow.nodes.1.data.action_type', 'unsubscribe_contact');

        $this->patchJson("/api/v1/visual-automations/{$automation->id}", ['workflow' => ['nodes' => [], 'edges' => []]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('workflow.nodes');
    }

    public function test_update_refuses_a_live_automation_but_changes_its_projects(): void
    {
        $user = $this->actingUser();
        $automation = VisualAutomation::factory()->for($user)->live()->create(['name' => 'Running']);
        $project = Project::factory()->create(['client_id' => $user->client_id, 'user_id' => $user->id]);

        $this->patchJson("/api/v1/visual-automations/{$automation->id}", ['name' => 'Changed', 'project_ids' => [$project->id]])
            ->assertUnprocessable()
            ->assertJsonPath('errors.workflow.0', 'This automation is live. Pause it before you change it.');

        $this->assertSame('Running', $automation->fresh()->name);
        $this->assertSame(0, $automation->projects()->count());

        $this->patchJson("/api/v1/visual-automations/{$automation->id}", ['project_ids' => [$project->id]])
            ->assertOk()
            ->assertJsonPath('data.project_ids', [$project->id]);
    }

    public function test_update_and_delete_hide_another_client(): void
    {
        $this->actingUser();
        $foreign = VisualAutomation::factory()->create(['name' => 'Foreign']);

        $this->patchJson("/api/v1/visual-automations/{$foreign->id}", ['name' => 'Stolen'])->assertNotFound();
        $this->deleteJson("/api/v1/visual-automations/{$foreign->id}")->assertNotFound();
        $this->patchJson("/api/v1/visual-automations/{$foreign->id}/status", ['status' => 'live'])->assertNotFound();

        $this->assertSame('Foreign', $foreign->fresh()->name);
    }

    public function test_destroy_deletes_the_automation_with_its_enrollments_and_projects(): void
    {
        $user = $this->actingUser();
        $automation = VisualAutomation::factory()->for($user)->live()->create();
        $project = Project::factory()->create(['client_id' => $user->client_id, 'user_id' => $user->id]);
        $automation->syncProjects([$project->id]);
        VisualAutomationEnrollment::factory()->for($automation)->create();

        $this->deleteJson("/api/v1/visual-automations/{$automation->id}")->assertNoContent();

        $this->assertModelMissing($automation);
        $this->assertSame(0, VisualAutomationEnrollment::query()->count());
        $this->assertDatabaseMissing('projectables', ['projectable_id' => $automation->id, 'projectable_type' => $automation->getMorphClass()]);
    }

    public function test_status_activates_and_pauses_an_automation(): void
    {
        $user = $this->actingUser();
        $list = MailList::factory()->for($user)->create();
        $tag = Tag::factory()->for($user)->create();
        $automation = VisualAutomation::factory()->for($user)->create(['workflow' => $this->workflow($list->id, $tag->id)]);

        $this->patchJson("/api/v1/visual-automations/{$automation->id}/status", ['status' => 'live'])
            ->assertOk()
            ->assertJsonPath('data.status', 'live');

        $this->assertSame(VisualAutomation::STATUS_LIVE, $automation->fresh()->status);

        $this->patchJson("/api/v1/visual-automations/{$automation->id}/status", ['status' => 'draft'])
            ->assertOk()
            ->assertJsonPath('data.status', 'draft');
    }

    public function test_status_returns_the_activation_problems(): void
    {
        $user = $this->actingUser();
        $list = MailList::factory()->for($user)->create();
        $sequence = Sequence::factory()->for($user)->create(['status' => SequenceStatus::Draft]);
        $workflow = $this->workflow($list->id, 0);
        $workflow['nodes'][1]['data'] = ['action_type' => 'add_sequence', 'value' => $sequence->id];
        $automation = VisualAutomation::factory()->for($user)->create(['workflow' => $workflow]);

        $this->patchJson("/api/v1/visual-automations/{$automation->id}/status", ['status' => 'live'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.status.0', 'The selected sequence must be live before it can be used in an automation.');

        $this->patchJson("/api/v1/visual-automations/{$automation->id}/status", ['status' => 'running'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        $this->assertSame(VisualAutomation::STATUS_DRAFT, $automation->fresh()->status);
    }

    public function test_a_viewer_token_can_read_but_cannot_write(): void
    {
        $admin = User::factory()->create();
        $viewer = User::factory()->create(['client_id' => $admin->client_id, 'role' => UserRole::Viewer->value]);
        $automation = VisualAutomation::factory()->for($admin)->create(['name' => 'Shared flow']);
        $token = $viewer->createToken('viewer')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/visual-automations')->assertOk()->assertJsonPath('data.0.name', 'Shared flow');
        $this->resetAuth();
        $this->withToken($token)->getJson("/api/v1/visual-automations/{$automation->id}")->assertOk();

        foreach ([
            ['postJson', '/api/v1/visual-automations', ['name' => 'Blocked', 'workflow' => $automation->workflow]],
            ['patchJson', "/api/v1/visual-automations/{$automation->id}", ['name' => 'Blocked']],
            ['patchJson', "/api/v1/visual-automations/{$automation->id}/status", ['status' => 'live']],
            ['deleteJson', "/api/v1/visual-automations/{$automation->id}", []],
        ] as [$method, $uri, $body]) {
            $this->resetAuth();
            $this->withToken($token)->{$method}($uri, $body)->assertForbidden();
        }

        $this->assertSame('Shared flow', $automation->fresh()->name);
        $this->assertSame(VisualAutomation::STATUS_DRAFT, $automation->fresh()->status);
        $this->assertSame(1, VisualAutomation::query()->count());
    }

    private function resetAuth(): void
    {
        $this->app['auth']->forgetGuards();
    }

    private function actingUser(): User
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    /**
     * A trigger and one action. A tag id of 0 leaves the action for the test to set.
     *
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>}
     */
    private function workflow(int $listId, int $tagId): array
    {
        return [
            'nodes' => [
                ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => ['trigger_type' => 'contact_added_to_list', 'value' => $listId]],
                ['id' => 'action-1', 'type' => 'action', 'position' => ['x' => 0, 'y' => 200], 'data' => ['action_type' => 'add_tag', 'value' => $tagId]],
            ],
            'edges' => [
                ['id' => 'edge-1', 'source' => 'trigger-1', 'target' => 'action-1'],
            ],
        ];
    }
}

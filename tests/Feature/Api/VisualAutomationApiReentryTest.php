<?php

namespace Tests\Feature\Api;

use App\Models\Contact;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Models\VisualAutomationEnrollment;
use App\Support\VisualAutomationReentry;
use App\Support\VisualAutomationWorkflowValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The REST API of visual automations with the re-entry setting, the
 * start_automation action and the counts of contacts.
 */
class VisualAutomationApiReentryTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        Sanctum::actingAs($this->user, ['*']);
    }

    /**
     * @param  array<string, mixed>  $actionData
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>}
     */
    private static function workflow(array $actionData = ['action_type' => 'unsubscribe_contact']): array
    {
        return [
            'nodes' => [
                ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => ['trigger_type' => 'api']],
                ['id' => 'action-1', 'type' => 'action', 'position' => ['x' => 0, 'y' => 200], 'data' => $actionData],
            ],
            'edges' => [['id' => 'edge-1', 'source' => 'trigger-1', 'target' => 'action-1']],
        ];
    }

    public function test_store_saves_the_re_entry_setting(): void
    {
        $this->postJson('/api/v1/visual-automations', [
            'name' => 'Flow',
            'workflow' => self::workflow(),
            'reentry' => VisualAutomationReentry::AFTER_EXIT,
            'reentry_wait_days' => 7,
        ])->assertCreated()
            ->assertJsonPath('data.reentry', 'after_exit')
            ->assertJsonPath('data.reentry_wait_days', 7);

        $automation = VisualAutomation::query()->sole();
        $this->assertSame('after_exit', $automation->reentry);
        $this->assertSame(7, (int) $automation->reentry_wait_days);
    }

    public function test_store_without_re_entry_uses_never(): void
    {
        $this->postJson('/api/v1/visual-automations', ['name' => 'Flow', 'workflow' => self::workflow()])
            ->assertCreated()
            ->assertJsonPath('data.reentry', 'never')
            ->assertJsonPath('data.reentry_wait_days', null);
    }

    public function test_store_rejects_a_bad_re_entry_setting(): void
    {
        $this->postJson('/api/v1/visual-automations', [
            'name' => 'Flow',
            'workflow' => self::workflow(),
            'reentry' => 'always',
            'reentry_wait_days' => 400,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors([
                'reentry' => VisualAutomationReentry::MODE_MESSAGE,
                'reentry_wait_days' => VisualAutomationReentry::WAIT_MESSAGE,
            ]);

        $this->assertSame(0, VisualAutomation::query()->count());
    }

    public function test_update_keeps_the_setting_when_it_is_not_sent_and_never_clears_the_wait(): void
    {
        $automation = VisualAutomation::factory()->for($this->user)->create([
            'workflow' => self::workflow(),
            'reentry' => VisualAutomationReentry::AFTER_EXIT,
            'reentry_wait_days' => 3,
        ]);

        $this->patchJson("/api/v1/visual-automations/{$automation->id}", ['name' => 'Renamed'])
            ->assertOk()
            ->assertJsonPath('data.reentry', 'after_exit')
            ->assertJsonPath('data.reentry_wait_days', 3);

        $this->patchJson("/api/v1/visual-automations/{$automation->id}", ['reentry' => VisualAutomationReentry::NEVER])
            ->assertOk()
            ->assertJsonPath('data.name', 'Renamed')
            ->assertJsonPath('data.reentry', 'never')
            ->assertJsonPath('data.reentry_wait_days', null);
    }

    public function test_update_refuses_a_re_entry_change_on_a_live_automation(): void
    {
        $automation = VisualAutomation::factory()->for($this->user)->live()->create(['reentry' => VisualAutomationReentry::NEVER]);

        $this->patchJson("/api/v1/visual-automations/{$automation->id}", ['reentry' => VisualAutomationReentry::AFTER_EXIT])
            ->assertUnprocessable()
            ->assertJsonPath('errors.workflow.0', 'This automation is live. Pause it before you change it.');

        $this->assertSame(VisualAutomationReentry::NEVER, $automation->fresh()->reentry);
    }

    public function test_update_refuses_a_step_that_starts_its_own_automation(): void
    {
        $automation = VisualAutomation::factory()->for($this->user)->create(['workflow' => self::workflow()]);

        $this->patchJson("/api/v1/visual-automations/{$automation->id}", [
            'workflow' => self::workflow(['action_type' => 'start_automation', 'value' => $automation->id]),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['workflow.nodes.1.data.value' => VisualAutomationWorkflowValidator::SELF_START_MESSAGE]);
    }

    public function test_destroy_refuses_an_automation_that_another_automation_starts(): void
    {
        $target = VisualAutomation::factory()->for($this->user)->create(['workflow' => self::workflow()]);
        $starter = VisualAutomation::factory()->for($this->user)->create([
            'name' => 'Starter',
            'workflow' => self::workflow(['action_type' => 'start_automation', 'value' => $target->id]),
        ]);

        $this->deleteJson("/api/v1/visual-automations/{$target->id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('automation');

        $this->assertModelExists($target);

        $starter->delete();

        $this->deleteJson("/api/v1/visual-automations/{$target->id}")->assertNoContent();
        $this->assertModelMissing($target);
    }

    public function test_enrollments_count_counts_contacts_not_enrollments(): void
    {
        $automation = VisualAutomation::factory()->for($this->user)->live()->create([
            'reentry' => VisualAutomationReentry::AFTER_EXIT,
        ]);
        $contact = Contact::factory()->for($this->user)->create();
        VisualAutomationEnrollment::factory()->for($automation)->completed()->create(['contact_id' => $contact->id]);
        VisualAutomationEnrollment::factory()->for($automation)->create(['contact_id' => $contact->id]);
        VisualAutomationEnrollment::factory()->for($automation)->completed()->create();

        $this->getJson("/api/v1/visual-automations/{$automation->id}")
            ->assertOk()
            ->assertJsonPath('data.enrollments_count', 2)
            ->assertJsonPath('data.active_enrollments_count', 1);
    }
}

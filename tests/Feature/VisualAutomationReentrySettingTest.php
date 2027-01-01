<?php

namespace Tests\Feature;

use App\Models\MailList;
use App\Models\Tag;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Support\VisualAutomationReentry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The save, the validation and the display of the re-entry setting.
 */
class VisualAutomationReentrySettingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
    }

    public function test_store_saves_the_reentry_setting(): void
    {
        $response = $this->actingAs($this->user)->post(route('visual-automations.store'), [
            ...$this->payload(),
            'reentry' => VisualAutomationReentry::AFTER_EXIT,
            'reentry_wait_days' => 30,
        ]);

        $response->assertSessionHasNoErrors();
        $automation = VisualAutomation::query()->withoutGlobalScopes()->where('user_id', $this->user->id)->sole();
        $this->assertSame(VisualAutomationReentry::AFTER_EXIT, $automation->reentry);
        $this->assertSame(30, $automation->reentry_wait_days);
    }

    public function test_store_without_the_setting_keeps_one_entry_only(): void
    {
        $this->actingAs($this->user)->post(route('visual-automations.store'), $this->payload())
            ->assertSessionHasNoErrors();

        $automation = VisualAutomation::query()->withoutGlobalScopes()->where('user_id', $this->user->id)->sole();
        $this->assertSame(VisualAutomationReentry::NEVER, $automation->reentry);
        $this->assertNull($automation->reentry_wait_days);
    }

    public function test_update_saves_the_reentry_setting(): void
    {
        $automation = VisualAutomation::factory()->for($this->user)->create();

        $this->actingAs($this->user)->put(route('visual-automations.update', $automation), [
            ...$this->payload(),
            'reentry' => VisualAutomationReentry::AFTER_EXIT,
            'reentry_wait_days' => 0,
        ])->assertSessionHasNoErrors();

        $automation->refresh();
        $this->assertSame(VisualAutomationReentry::AFTER_EXIT, $automation->reentry);
        $this->assertSame(0, $automation->reentry_wait_days);
    }

    public function test_update_without_the_setting_keeps_the_stored_setting(): void
    {
        $automation = VisualAutomation::factory()->for($this->user)->create([
            'reentry' => VisualAutomationReentry::AFTER_EXIT,
            'reentry_wait_days' => 5,
        ]);

        $this->actingAs($this->user)->put(route('visual-automations.update', $automation), $this->payload())
            ->assertSessionHasNoErrors();

        $automation->refresh();
        $this->assertSame(VisualAutomationReentry::AFTER_EXIT, $automation->reentry);
        $this->assertSame(5, $automation->reentry_wait_days);
    }

    public function test_never_clears_the_wait_time(): void
    {
        $automation = VisualAutomation::factory()->for($this->user)->create([
            'reentry' => VisualAutomationReentry::AFTER_EXIT,
            'reentry_wait_days' => 5,
        ]);

        $this->actingAs($this->user)->put(route('visual-automations.update', $automation), [
            ...$this->payload(),
            'reentry' => VisualAutomationReentry::NEVER,
            'reentry_wait_days' => 5,
        ])->assertSessionHasNoErrors();

        $automation->refresh();
        $this->assertSame(VisualAutomationReentry::NEVER, $automation->reentry);
        $this->assertNull($automation->reentry_wait_days);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function validSettings(): array
    {
        return [
            'never' => [['reentry' => 'never']],
            'after exit with no wait value' => [['reentry' => 'after_exit', 'reentry_wait_days' => null]],
            'after exit at once' => [['reentry' => 'after_exit', 'reentry_wait_days' => 0]],
            'after exit after one year' => [['reentry' => 'after_exit', 'reentry_wait_days' => 365]],
        ];
    }

    /**
     * @param  array<string, mixed>  $setting
     */
    #[DataProvider('validSettings')]
    public function test_store_accepts_a_valid_setting(array $setting): void
    {
        $this->actingAs($this->user)->post(route('visual-automations.store'), [...$this->payload(), ...$setting])
            ->assertSessionHasNoErrors();
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function invalidSettings(): array
    {
        $reentry = 'Select "Only one time" or "Again after the contact leaves" for re-entry.';
        $wait = 'Enter a wait time from 0 to 365 days.';

        return [
            'an unknown mode' => [['reentry' => 'always'], 'reentry', $reentry],
            'an empty mode' => [['reentry' => null], 'reentry', $reentry],
            'a mode that is not text' => [['reentry' => ['after_exit']], 'reentry', $reentry],
            'a negative wait' => [['reentry' => 'after_exit', 'reentry_wait_days' => -1], 'reentry_wait_days', $wait],
            'a wait over one year' => [['reentry' => 'after_exit', 'reentry_wait_days' => 366], 'reentry_wait_days', $wait],
            'a wait that is not a number' => [['reentry' => 'after_exit', 'reentry_wait_days' => 'soon'], 'reentry_wait_days', $wait],
            'a wait with a fraction' => [['reentry' => 'after_exit', 'reentry_wait_days' => 1.5], 'reentry_wait_days', $wait],
        ];
    }

    /**
     * @param  array<string, mixed>  $setting
     */
    #[DataProvider('invalidSettings')]
    public function test_store_rejects_an_invalid_setting(array $setting, string $field, string $message): void
    {
        $this->actingAs($this->user)->post(route('visual-automations.store'), [...$this->payload(), ...$setting])
            ->assertSessionHasErrors([$field => $message]);

        $this->assertSame(0, VisualAutomation::query()->withoutGlobalScopes()->where('user_id', $this->user->id)->count());
    }

    /**
     * @param  array<string, mixed>  $setting
     */
    #[DataProvider('invalidSettings')]
    public function test_update_rejects_an_invalid_setting(array $setting, string $field, string $message): void
    {
        $automation = VisualAutomation::factory()->for($this->user)->create();

        $this->actingAs($this->user)->put(route('visual-automations.update', $automation), [...$this->payload(), ...$setting])
            ->assertSessionHasErrors([$field => $message]);

        $this->assertSame(VisualAutomationReentry::NEVER, $automation->refresh()->reentry);
    }

    public function test_a_live_automation_keeps_its_setting(): void
    {
        $automation = VisualAutomation::factory()->for($this->user)->live()->create();

        $this->actingAs($this->user)->put(route('visual-automations.update', $automation), [
            ...$this->payload(),
            'reentry' => VisualAutomationReentry::AFTER_EXIT,
        ])->assertSessionHasErrors('workflow');

        $this->assertSame(VisualAutomationReentry::NEVER, $automation->refresh()->reentry);
    }

    public function test_the_builder_shows_the_setting(): void
    {
        $automation = VisualAutomation::factory()->for($this->user)->create([
            'reentry' => VisualAutomationReentry::AFTER_EXIT,
            'reentry_wait_days' => 14,
        ]);

        $this->actingAs($this->user)->get(route('visual-automations.show', $automation))
            ->assertInertia(fn (Assert $page) => $page
                ->where('automation.reentry', VisualAutomationReentry::AFTER_EXIT)
                ->where('automation.reentry_wait_days', 14));
    }

    public function test_another_client_cannot_change_the_setting(): void
    {
        $automation = VisualAutomation::factory()->for($this->user)->create();
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->put(route('visual-automations.update', $automation), [
            ...$this->payload($stranger),
            'reentry' => VisualAutomationReentry::AFTER_EXIT,
            'reentry_wait_days' => 1,
        ])->assertNotFound();

        $this->assertSame(VisualAutomationReentry::NEVER, $automation->refresh()->reentry);
    }

    /**
     * @return array{name: string, workflow: array<string, mixed>}
     */
    private function payload(?User $user = null): array
    {
        $user ??= $this->user;
        $list = MailList::factory()->for($user)->create();
        $tag = Tag::factory()->for($user)->create();

        return [
            'name' => 'Repeat buyers',
            'workflow' => [
                'nodes' => [
                    ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => ['trigger_type' => 'contact_added_to_list', 'value' => $list->id]],
                    ['id' => 'action-1', 'type' => 'action', 'position' => ['x' => 0, 'y' => 280], 'data' => ['action_type' => 'add_tag', 'value' => $tag->id]],
                ],
                'edges' => [['id' => 'edge-1', 'source' => 'trigger-1', 'target' => 'action-1']],
            ],
        ];
    }
}

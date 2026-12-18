<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * A user can hide the setup guide and open it again. The server keeps the
 * choice for each user, so it stays after a reload, in another browser and
 * after a new login.
 */
class SetupGuideVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_hide_the_setup_guide(): void
    {
        Carbon::setTestNow('2026-12-18 10:00:00');
        $user = User::factory()->create();

        $this->actingAs($user)
            ->from(route('dashboard'))
            ->post(route('setup-guide.hide'))
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('success');

        $this->assertSame('2026-12-18 10:00:00', $user->fresh()->setup_guide_hidden_at?->toDateTimeString());
    }

    public function test_user_can_show_the_setup_guide_again(): void
    {
        $user = User::factory()->create(['setup_guide_hidden_at' => now()]);

        $this->actingAs($user)
            ->from(route('dashboard'))
            ->post(route('setup-guide.show'))
            ->assertRedirect(route('dashboard'));

        $this->assertNull($user->fresh()->setup_guide_hidden_at);
    }

    public function test_hiding_the_guide_does_not_hide_it_for_a_teammate(): void
    {
        $user = User::factory()->create();
        $teammate = User::factory()->teammateOf($user)->create();

        $this->actingAs($user)->post(route('setup-guide.hide'));

        $this->assertNotNull($user->fresh()->setup_guide_hidden_at);
        $this->assertNull($teammate->fresh()->setup_guide_hidden_at);
    }

    public function test_showing_the_guide_again_does_not_change_a_teammate(): void
    {
        $user = User::factory()->create(['setup_guide_hidden_at' => now()]);
        $teammate = User::factory()->teammateOf($user)->create(['setup_guide_hidden_at' => now()]);

        $this->actingAs($user)->post(route('setup-guide.show'));

        $this->assertNull($user->fresh()->setup_guide_hidden_at);
        $this->assertNotNull($teammate->fresh()->setup_guide_hidden_at);
    }

    public function test_a_viewer_can_hide_the_own_setup_guide(): void
    {
        $admin = User::factory()->create();
        $viewer = User::factory()->create([
            'client_id' => $admin->client_id,
            'role' => UserRole::Viewer->value,
        ]);

        $this->actingAs($viewer)->post(route('setup-guide.hide'))->assertRedirect();

        $this->assertNotNull($viewer->fresh()->setup_guide_hidden_at);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->post(route('setup-guide.hide'))->assertRedirect(route('login'));
        $this->post(route('setup-guide.show'))->assertRedirect(route('login'));
    }

    public function test_the_shared_checklist_says_if_the_user_hid_the_guide(): void
    {
        $user = User::factory()->create();

        $this->assertFalse($this->sharedChecklist($user)['hidden']);

        $this->actingAs($user)->post(route('setup-guide.hide'));

        $this->assertTrue($this->sharedChecklist($user->fresh())['hidden']);
    }

    public function test_the_shared_checklist_keeps_the_steps_when_the_guide_is_hidden(): void
    {
        $user = User::factory()->create(['setup_guide_hidden_at' => now()]);

        $checklist = $this->sharedChecklist($user);

        $this->assertSame(6, $checklist['total']);
        $this->assertCount(6, $checklist['steps']);
    }

    /**
     * @return array{steps: array<int, array<string, mixed>>, completed: int, total: int, hidden: bool}
     */
    private function sharedChecklist(User $user): array
    {
        $response = $this->actingAs($user)->get(route('dashboard'))->assertOk();

        return $response->original->getData()['page']['props']['onboardingChecklist'];
    }
}

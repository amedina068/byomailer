<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Newsletter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * A session can end while a dashboard page is open. The next save or visit
 * of that page must tell the user what happened and bring the user back to
 * the page after the login.
 */
class SessionExpiryTest extends TestCase
{
    use RefreshDatabase;

    private const SESSION_ENDED = 'Your session ended. Log in again.';

    private const PAGE_EXPIRED = 'The page expired. Save again to keep your changes.';

    protected function setUp(): void
    {
        parent::setUp();

        // The CSRF check is off while the environment is `testing`.
        $this->app['env'] = 'local';
    }

    public function test_a_save_after_the_session_ended_goes_to_the_login_page_with_a_message(): void
    {
        $user = User::factory()->create();
        $newsletter = Newsletter::factory()->create(['client_id' => $user->client_id, 'user_id' => $user->id]);
        $page = route('newsletters.content.show', $newsletter);

        $response = $this->withHeaders(['X-Inertia' => 'true', 'Referer' => $page])
            ->patch(route('newsletters.content.update', $newsletter), ['subject' => 'After expiry subject']);

        $response->assertStatus(303);
        $response->assertRedirect(route('login'));
        $response->assertSessionHas('status', self::SESSION_ENDED);
        $response->assertSessionHas('url.intended', $page);
    }

    public function test_the_login_page_shows_the_message_and_the_login_returns_to_the_page(): void
    {
        $user = User::factory()->create();
        $newsletter = Newsletter::factory()->create(['client_id' => $user->client_id, 'user_id' => $user->id]);
        $page = route('newsletters.content.show', $newsletter);

        $this->withHeaders(['X-Inertia' => 'true', 'Referer' => $page])
            ->patch(route('newsletters.content.update', $newsletter), ['subject' => 'After expiry subject']);

        $this->flushHeaders();
        $this->app['env'] = 'testing';

        $this->get(route('login'))->assertInertia(fn (AssertableInertia $inertia) => $inertia
            ->component('auth/Login')
            ->where('status', self::SESSION_ENDED));

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect($page);
    }

    public function test_an_expired_token_with_a_live_session_goes_back_with_a_message(): void
    {
        $user = User::factory()->create();
        $newsletter = Newsletter::factory()->create(['client_id' => $user->client_id, 'user_id' => $user->id]);
        $page = route('newsletters.content.show', $newsletter);

        $response = $this->actingAs($user)
            ->withHeaders(['X-Inertia' => 'true', 'Referer' => $page])
            ->patch(route('newsletters.content.update', $newsletter), ['subject' => 'After expiry subject']);

        $response->assertStatus(303);
        $response->assertRedirect($page);
        $response->assertSessionHas('error', self::PAGE_EXPIRED);
    }

    public function test_a_plain_form_post_with_an_expired_token_keeps_the_419_page(): void
    {
        $this->post(route('logout'))->assertStatus(419);
    }

    public function test_a_page_visit_after_the_session_ended_goes_to_the_login_page_with_a_message(): void
    {
        $response = $this->withHeaders([
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(Request::create('/')),
        ])->get(route('newsletters.index'));

        $response->assertRedirect(route('login'));
        $response->assertSessionHas('status', self::SESSION_ENDED);
        $response->assertSessionHas('url.intended', route('newsletters.index'));
    }

    public function test_a_first_visit_without_a_session_goes_to_the_login_page_without_a_message(): void
    {
        $response = $this->get(route('newsletters.index'));

        $response->assertRedirect(route('login'));
        $response->assertSessionMissing('status');
    }
}

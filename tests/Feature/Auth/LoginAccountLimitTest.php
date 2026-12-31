<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Support\KnownDevice;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Many addresses cannot try passwords for one account, and a stranger who
 * uses all the tries cannot lock the owner out.
 */
class LoginAccountLimitTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['email' => 'ana@example.com']);
    }

    private function login(string $password, string $ip, ?string $device = null): TestResponse
    {
        Auth::forgetGuards();
        $this->flushSession();
        $this->defaultCookies = $device === null ? [] : [KnownDevice::COOKIE => $device];

        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post('/login', ['email' => 'ana@example.com', 'password' => $password]);
    }

    private function useAllTries(): void
    {
        for ($i = 1; $i <= 20; $i++) {
            $this->login("guess-{$i}", "203.0.113.{$i}");
        }
    }

    private function deviceOf(TestResponse $response): string
    {
        return (string) $response->getCookie(KnownDevice::COOKIE)?->getValue();
    }

    public function test_many_addresses_cannot_try_passwords_for_one_account(): void
    {
        $this->useAllTries();

        $this->login('password', '203.0.113.99')->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_an_unknown_email_gets_the_same_answer(): void
    {
        $this->useAllTries();
        $known = $this->login('x', '203.0.113.99')->getSession()->get('errors')->first('email');

        $this->user->forceFill(['email' => 'other@example.com'])->save();
        $unknown = $this->login('x', '203.0.113.98')->getSession()->get('errors')->first('email');

        $this->assertSame($known, $unknown);
    }

    public function test_the_owner_logs_in_on_a_known_device_during_an_attack(): void
    {
        $device = $this->deviceOf($this->login('password', '198.51.100.1'));
        $this->useAllTries();

        $this->login('password', '198.51.100.1', $device)->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->user);
    }

    public function test_a_password_reset_makes_the_device_known(): void
    {
        $this->useAllTries();

        $device = $this->deviceOf($this->post('/reset-password', [
            'token' => Password::createToken($this->user),
            'email' => 'ana@example.com',
            'password' => 'a-new-Passw0rd!',
            'password_confirmation' => 'a-new-Passw0rd!',
        ]));

        $this->login('a-new-Passw0rd!', '198.51.100.1', $device)->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->user);
    }

    public function test_a_known_device_has_a_limit_too(): void
    {
        $device = $this->deviceOf($this->login('password', '198.51.100.1'));

        for ($i = 1; $i <= 20; $i++) {
            $this->login("guess-{$i}", "203.0.113.{$i}", $device);
        }

        $this->login('password', '198.51.100.1', $device)->assertSessionHasErrors('email');
    }

    public function test_the_cookie_does_not_help_for_another_account_or_after_a_new_password(): void
    {
        $other = User::factory()->create();
        $device = $this->deviceOf($this->login('password', '198.51.100.1'));
        $request = request()->duplicate(cookies: [KnownDevice::COOKIE => $device]);

        $this->assertNotNull(KnownDevice::idFor($request, 'ana@example.com'));
        $this->assertNull(KnownDevice::idFor($request, $other->email));

        $this->user->forceFill(['password' => 'a-new-Passw0rd!'])->save();
        $this->assertNull(KnownDevice::idFor($request, 'ana@example.com'));
    }

    public function test_a_password_change_in_the_profile_keeps_the_device_known(): void
    {
        $response = $this->actingAs($this->user)->put('/settings/password', [
            'current_password' => 'password',
            'password' => 'a-new-Passw0rd!',
            'password_confirmation' => 'a-new-Passw0rd!',
        ]);
        $device = $this->deviceOf($response);
        $this->useAllTries();

        $this->login('a-new-Passw0rd!', '198.51.100.1', $device)->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->user);
    }

    public function test_the_login_link_of_the_password_command_lets_the_owner_in_during_an_attack(): void
    {
        $this->useAllTries();

        Artisan::call('byomailer:user:password', ['email' => 'ana@example.com', '--generate' => true, '--json' => true]);
        $data = json_decode(Artisan::output(), true)['data'];

        $this->flushSession();
        Auth::forgetGuards();
        $device = $this->deviceOf($this->get($data['login_url']));
        $this->assertAuthenticatedAs($this->user);

        $this->login($data['generated_password'], '198.51.100.1', $device)->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->user);
    }

    public function test_another_spelling_of_the_email_does_not_log_in(): void
    {
        $this->compareEmailsAsMySql();

        $this->post('/login', ['email' => "an\u{200B}a@example.com", 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    /**
     * MySQL ignores some characters when it compares an email. SQLite
     * does not, so this provider finds the user as MySQL does.
     */
    private function compareEmailsAsMySql(): void
    {
        Auth::provider('as-mysql', fn ($app, array $config) => new class($app['hash'], $config['model']) extends EloquentUserProvider
        {
            public function retrieveByCredentials(array $credentials)
            {
                $credentials['email'] = str_replace("\u{200B}", '', $credentials['email']);

                return parent::retrieveByCredentials($credentials);
            }
        });
        config(['auth.providers.users.driver' => 'as-mysql']);
        Auth::forgetGuards();
    }
}

<?php

namespace Tests\Feature\Settings;

use App\Enums\UserRole;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Models\EmailCredential;
use App\Models\EmailIdentity;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The email identities, the AWS credentials and the storage settings belong to
 * the whole account. Only an admin of the account can open or change them, the
 * same as the webhook settings.
 */
class AdminOnlySettingsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The route-name prefixes of the admin-only settings.
     *
     * @var list<string>
     */
    private const ADMIN_ONLY_ROUTE_PREFIXES = [
        'identities.',
        'email-credentials.',
        'storage-setting.',
        'onboarding.aws',
    ];

    /**
     * @return array<string, array{0: string, 1: string, 2: bool, 3: array<string, mixed>}>
     */
    public static function adminOnlyRoutes(): array
    {
        return [
            'identities index' => ['GET', 'identities.index', false, []],
            'identities create' => ['GET', 'identities.create', false, []],
            'identities aws list' => ['GET', 'identities.aws-list', false, []],
            'identities aws details' => ['GET', 'identities.aws-details', false, []],
            'identities store' => ['POST', 'identities.store', false, ['email' => 'evil@example.org']],
            'identities show' => ['GET', 'identities.show', true, []],
            'identities destroy' => ['DELETE', 'identities.destroy', true, []],
            'identities refresh' => ['PATCH', 'identities.refresh', true, []],
            'identities tracking' => ['PUT', 'identities.update-tracking', true, ['open_tracking_enabled' => false, 'click_tracking_enabled' => false]],
            'identities reply-to' => ['PUT', 'identities.update-reply-to', true, ['reply_to_email' => 'evil@example.org']],
            'identities custom tracking domain' => ['PUT', 'identities.update-custom-tracking-domain', true, ['custom_tracking_domain' => 'evil.example.org']],
            'identities custom tracking domain check' => ['POST', 'identities.check-custom-tracking-domain', true, []],
            'identities custom link domain' => ['PUT', 'identities.update-custom-link-domain', true, ['custom_link_domain' => 'evil.example.org']],
            'identities custom link domain check' => ['POST', 'identities.check-custom-link-domain', true, []],
            'email credentials index' => ['GET', 'email-credentials.index', false, []],
            'email credentials store' => ['POST', 'email-credentials.store', false, ['access_key' => 'AKIAQAQAQAQAQAQAQAQA', 'secret_key' => 'abc', 'region' => 'us-east-1']],
            'email credentials refresh quota' => ['POST', 'email-credentials.refresh-quota', false, []],
            'email credentials recheck permissions' => ['POST', 'email-credentials.recheck-permissions', false, []],
            'storage index' => ['GET', 'storage-setting.index', false, []],
            'storage store' => ['POST', 'storage-setting.store', false, []],
            'storage test' => ['POST', 'storage-setting.test', false, []],
            'storage destroy' => ['DELETE', 'storage-setting.destroy', false, []],
            'onboarding aws' => ['GET', 'onboarding.aws', false, []],
            'onboarding aws credentials' => ['POST', 'onboarding.aws.credentials', false, ['access_key' => 'AKIAQAQAQAQAQAQAQAQA', 'secret_key' => 'abc', 'region' => 'us-east-1']],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('adminOnlyRoutes')]
    public function test_an_admin_passes_the_role_check(string $method, string $routeName, bool $needsIdentity, array $payload): void
    {
        $admin = User::factory()->create();

        $response = $this->callRoute($admin, $method, $routeName, $needsIdentity, $payload);

        $this->assertNotSame(403, $response->getStatusCode(), "An admin got 403 on {$routeName}.");
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('adminOnlyRoutes')]
    public function test_the_instance_owner_passes_the_role_check(string $method, string $routeName, bool $needsIdentity, array $payload): void
    {
        $owner = User::factory()->owner()->create();

        $response = $this->callRoute($owner, $method, $routeName, $needsIdentity, $payload);

        $this->assertNotSame(403, $response->getStatusCode(), "The owner got 403 on {$routeName}.");
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('adminOnlyRoutes')]
    public function test_an_editor_gets_403(string $method, string $routeName, bool $needsIdentity, array $payload): void
    {
        $editor = $this->member(UserRole::Editor);

        $this->callRoute($editor, $method, $routeName, $needsIdentity, $payload)->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('adminOnlyRoutes')]
    public function test_a_viewer_gets_403(string $method, string $routeName, bool $needsIdentity, array $payload): void
    {
        $viewer = $this->member(UserRole::Viewer);

        $this->callRoute($viewer, $method, $routeName, $needsIdentity, $payload)->assertForbidden();
    }

    public function test_an_editor_cannot_delete_or_change_an_identity(): void
    {
        $editor = $this->member(UserRole::Editor);
        $identity = $this->identityOf($editor);

        $this->actingAs($editor)->delete(route('identities.destroy', $identity))->assertForbidden();
        $this->actingAs($editor)
            ->put(route('identities.update-tracking', $identity), ['open_tracking_enabled' => false, 'click_tracking_enabled' => false])
            ->assertForbidden();

        $fresh = EmailIdentity::withoutGlobalScopes()->find($identity->id);
        $this->assertNotNull($fresh);
        $this->assertTrue((bool) $fresh->open_tracking_enabled);
        $this->assertTrue((bool) $fresh->click_tracking_enabled);
    }

    public function test_an_editor_cannot_replace_the_aws_keys(): void
    {
        $editor = $this->member(UserRole::Editor);
        $admin = User::query()->where('client_id', $editor->client_id)->where('role', UserRole::Admin->value)->firstOrFail();
        $credential = EmailCredential::factory()->for($admin)->create(['client_id' => $admin->client_id]);
        $accessKey = $credential->access_key;

        $this->actingAs($editor)
            ->post(route('email-credentials.store'), [
                'access_key' => 'AKIAQAQAQAQAQAQAQAQA',
                'secret_key' => str_repeat('a', 40),
                'region' => 'us-east-1',
            ])
            ->assertForbidden();

        $this->assertSame($accessKey, EmailCredential::withoutGlobalScopes()->find($credential->id)->access_key);
    }

    public function test_every_admin_only_settings_route_carries_the_admin_middleware(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RoutingRoute $route): bool => $this->isAdminOnlyRoute($route));

        $this->assertGreaterThanOrEqual(count(self::adminOnlyRoutes()), $routes->count());

        $unguarded = $routes
            ->reject(fn (RoutingRoute $route): bool => in_array(
                EnsureUserIsAdmin::class,
                app(Router::class)->gatherRouteMiddleware($route),
                true,
            ))
            ->map(fn (RoutingRoute $route): string => (string) $route->getName())
            ->values()
            ->all();

        $this->assertSame([], $unguarded);
    }

    public function test_the_settings_pages_share_the_role_that_the_menu_reads(): void
    {
        $editor = $this->member(UserRole::Editor);

        $this->actingAs($editor)
            ->get(route('profile.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('auth.user.role', UserRole::Editor->value));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function callRoute(User $user, string $method, string $routeName, bool $needsIdentity, array $payload): TestResponse
    {
        $parameters = $needsIdentity ? ['emailIdentity' => $this->identityOf($user)] : [];

        return $this->actingAs($user)->json($method, route($routeName, $parameters), $payload);
    }

    private function identityOf(User $user): EmailIdentity
    {
        return EmailIdentity::factory()->for($user)->create(['client_id' => $user->client_id]);
    }

    private function member(UserRole $role): User
    {
        $admin = User::factory()->create();

        return User::factory()->create([
            'client_id' => $admin->client_id,
            'role' => $role->value,
        ]);
    }

    private function isAdminOnlyRoute(RoutingRoute $route): bool
    {
        $name = (string) $route->getName();

        foreach (self::ADMIN_ONLY_ROUTE_PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return true;
            }
        }

        return false;
    }
}

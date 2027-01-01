<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Newsletter;
use App\Models\User;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A GET has no CSRF token, and `EnforceAccessLevel` lets a Viewer send it. So
 * a GET must not make a newsletter draft.
 */
class NewsletterDraftAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_viewer_cannot_make_a_draft_with_a_get(): void
    {
        $viewer = $this->member(UserRole::Viewer);

        $this->actingAs($viewer)->get('/newsletters/create')->assertOk();

        $this->assertSame(0, $this->drafts());
    }

    /**
     * The session cookie is `SameSite=Lax`, so the browser sends it when a
     * person opens a link from another site.
     */
    #[DataProvider('writeRoles')]
    public function test_a_link_from_another_site_does_not_make_a_draft(UserRole $role): void
    {
        $this->actingAs($this->member($role))
            ->withHeaders([
                'Referer' => 'https://other-site.example/',
                'Sec-Fetch-Site' => 'cross-site',
                'Sec-Fetch-Mode' => 'navigate',
            ])
            ->get('/newsletters/create')
            ->assertOk();

        $this->assertSame(0, $this->drafts());
    }

    public function test_a_viewer_cannot_make_a_draft_with_a_post(): void
    {
        $this->actingAs($this->member(UserRole::Viewer))->post('/newsletters')->assertForbidden();

        $this->assertSame(0, $this->drafts());
    }

    public function test_a_guest_cannot_make_a_draft(): void
    {
        $this->member(UserRole::Admin);

        $this->post('/newsletters')->assertRedirect(route('login'));

        $this->assertSame(0, $this->drafts());
    }

    #[DataProvider('writeRoles')]
    public function test_a_person_with_write_access_makes_one_draft_and_opens_it(UserRole $role): void
    {
        $member = $this->member($role);

        $response = $this->actingAs($member)->post('/newsletters', [
            'title' => 'May news',
            'subject' => 'Hello',
            'html_content' => '<p>Hello</p>',
        ]);

        $newsletter = Newsletter::withoutGlobalScopes()->sole();

        $response->assertRedirect(route('newsletters.content.show', $newsletter));
        $this->assertSame($member->client_id, $newsletter->client_id);
    }

    public function test_the_pages_with_no_parameter_do_not_write_for_a_viewer(): void
    {
        $this->actingAs($this->member(UserRole::Viewer));

        $uri = null;
        $writes = [];

        DB::listen(function (QueryExecuted $query) use (&$uri, &$writes): void {
            if ($uri !== null && preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql)) {
                $writes[$uri][] = $query->sql;
            }
        });

        $pages = $this->pagesWithNoParameter();

        foreach ($pages as $page) {
            $uri = $page;
            $status = $this->get('/'.$page)->getStatusCode();
            $uri = null;

            $this->assertLessThan(500, $status, "/{$page} answered {$status}.");
        }

        $this->assertContains('newsletters/create', $pages);
        $this->assertSame([], $writes);
    }

    /**
     * @return array<string, array{UserRole}>
     */
    public static function writeRoles(): array
    {
        return [
            'admin' => [UserRole::Admin],
            'editor' => [UserRole::Editor],
        ];
    }

    /**
     * @return list<string>
     */
    private function pagesWithNoParameter(): array
    {
        $pages = [];

        foreach (Route::getRoutes()->getRoutesByMethod()['GET'] as $route) {
            $needsLogin = collect(app(Router::class)->gatherRouteMiddleware($route))
                ->contains(fn ($middleware): bool => is_string($middleware) && str_starts_with($middleware, Authenticate::class));

            if ($needsLogin && $route->parameterNames() === [] && ! str_starts_with($route->uri(), 'api/')) {
                $pages[] = $route->uri();
            }
        }

        return $pages;
    }

    private function member(UserRole $role): User
    {
        $admin = User::factory()->create();

        return User::factory()->create([
            'client_id' => $admin->client_id,
            'role' => $role->value,
        ]);
    }

    private function drafts(): int
    {
        return Newsletter::withoutGlobalScopes()->count();
    }
}

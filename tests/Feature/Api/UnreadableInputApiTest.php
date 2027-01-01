<?php

namespace Tests\Feature\Api;

use App\Models\Contact;
use App\Models\Newsletter;
use App\Models\User;
use App\Models\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * The API refuses input that it cannot read or cannot use. It never answers
 * 200 for a change that it did not make.
 */
class UnreadableInputApiTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->actingAsTenant($this->user->client_id);
        Sanctum::actingAs($this->user, ['*']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function brokenBodies(): array
    {
        return ['broken' => ['{"name": "Grace"'], 'not an object' => ['"Grace"']];
    }

    #[DataProvider('brokenBodies')]
    public function test_a_broken_json_body_is_refused(string $body): void
    {
        $contact = Contact::factory()->for($this->user)->create(['name' => 'Ada']);

        $this->call('PATCH', "/api/v1/contacts/{$contact->id}", server: ['CONTENT_TYPE' => 'application/json'], content: $body)
            ->assertStatus(400)
            ->assertJsonPath('message', 'The request body is not a valid JSON object. Nothing was changed.');

        $this->assertSame('Ada', $contact->fresh()->name);
    }

    #[TestWith([''])]
    #[TestWith(['null'])]
    public function test_an_empty_body_is_accepted(string $body): void
    {
        $contact = Contact::factory()->for($this->user)->create();

        $this->call('POST', "/api/v1/contacts/{$contact->id}/unsubscribe", server: ['CONTENT_TYPE' => 'application/json'], content: $body)->assertOk();
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function badQueries(): array
    {
        return [
            'a list for a text' => ['contacts?search[]=a', 'search'],
            'a list for the email' => ['contacts?email[]=a', 'email'],
            'a list for the status' => ['newsletters?status[]=draft', 'status'],
            'per_page is a word' => ['contacts?per_page=abc', 'per_page'],
            'per_page is zero' => ['webhook-endpoints?per_page=0', 'per_page'],
            'the cursor is not encoded' => ['contacts?cursor=abc', 'cursor'],
            'the cursor is from another list' => ['contacts?cursor='.'eyJuYW1lIjoiYSIsIl9wb2ludHNUb05leHRJdGVtcyI6dHJ1ZX0', 'cursor'],
        ];
    }

    #[DataProvider('badQueries')]
    public function test_a_bad_query_parameter_is_refused(string $query, string $field): void
    {
        $this->getJson("/api/v1/{$query}")->assertUnprocessable()->assertJsonValidationErrors($field);
    }

    public function test_the_list_parameters_and_a_large_page_size_are_accepted(): void
    {
        $this->getJson('/api/v1/contacts?lists[]=1&tags[]=1&topics[]=1&per_page=500&cursor=')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 100);
    }

    public function test_an_empty_filter_does_not_make_a_newsletter_for_all_the_contacts(): void
    {
        $this->postJson('/api/v1/newsletters', ['title' => 'Sale', 'filters' => [(object) []]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['filters.0.category', 'filters.0.values']);

        $this->assertSame(0, Newsletter::query()->count());
    }

    public function test_a_change_of_the_webhook_url_is_refused(): void
    {
        $endpoint = WebhookEndpoint::factory()->for($this->user)->create();
        $url = $endpoint->url;

        $this->patchJson("/api/v1/webhook-endpoints/{$endpoint->id}", ['url' => 'https://other.example.com/hook', 'events' => []])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['url', 'events']);
        $this->patchJson("/api/v1/webhook-endpoints/{$endpoint->id}", ['url' => $url, 'events' => $endpoint->events, 'description' => 'New'])
            ->assertOk();

        $this->assertSame($url, $endpoint->fresh()->url);
        $this->assertSame('New', $endpoint->fresh()->description);
    }
}

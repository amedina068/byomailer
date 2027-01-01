<?php

namespace Tests\Feature\Api;

use App\Enums\SequenceStatus;
use App\Models\Contact;
use App\Models\EmailLog;
use App\Models\Newsletter;
use App\Models\Sequence;
use App\Models\User;
use App\Models\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The API accepts an empty body, each page size from 1 to 100, and the cursor
 * of each list. `UnreadableInputApiTest` has the input that the API refuses.
 */
class ApiInputChecksTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        Sanctum::actingAs($this->user, ['*']);
    }

    private function sendRawJson(string $method, string $uri, string $body): TestResponse
    {
        return $this->call($method, $uri, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $body);
    }

    public function test_an_empty_json_object_still_creates_a_draft_newsletter(): void
    {
        $response = $this->sendRawJson('POST', '/api/v1/newsletters', '{}');

        $response->assertCreated();
        $this->assertSame(1, Newsletter::query()->count());
    }

    public function test_an_empty_body_with_a_json_content_type_is_not_refused(): void
    {
        $response = $this->sendRawJson('GET', '/api/v1/tags', '');

        $response->assertOk();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function cursorPaginatedIndexes(): array
    {
        return [
            'contacts' => ['/api/v1/contacts'],
            'lists' => ['/api/v1/lists'],
            'email identities' => ['/api/v1/email-identities'],
            'email templates' => ['/api/v1/email-templates'],
            'newsletters' => ['/api/v1/newsletters'],
            'email logs' => ['/api/v1/email-logs'],
            'projects' => ['/api/v1/projects'],
            'sequences' => ['/api/v1/sequences'],
            'webhook endpoints' => ['/api/v1/webhook-endpoints'],
            'webhook deliveries' => ['/api/v1/webhook-endpoints/{endpoint}/deliveries'],
        ];
    }

    private function indexUri(string $uri): string
    {
        if (! str_contains($uri, '{endpoint}')) {
            return $uri;
        }

        $endpoint = WebhookEndpoint::factory()->create([
            'user_id' => $this->user->id,
            'client_id' => $this->user->client_id,
        ]);

        return str_replace('{endpoint}', (string) $endpoint->id, $uri);
    }

    #[DataProvider('cursorPaginatedIndexes')]
    public function test_a_page_size_from_1_to_100_is_accepted(string $uri): void
    {
        $uri = $this->indexUri($uri);

        $this->getJson($uri.'?per_page=1')->assertOk()->assertJsonPath('meta.per_page', 1);
        $this->getJson($uri.'?per_page=100')->assertOk()->assertJsonPath('meta.per_page', 100);
        $this->getJson($uri)->assertOk()->assertJsonPath('meta.per_page', 25);
    }

    public function test_the_next_cursor_of_the_contact_list_still_opens_the_next_page(): void
    {
        Contact::factory()->count(3)->create(['client_id' => $this->user->client_id]);

        $first = $this->getJson('/api/v1/contacts?per_page=2')->assertOk();
        $nextCursor = $first->json('meta.next_cursor');
        $this->assertIsString($nextCursor);

        $second = $this->getJson('/api/v1/contacts?per_page=2&cursor='.$nextCursor);

        $second->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame([], array_intersect($first->json('data.*.id'), $second->json('data.*.id')));
    }

    public function test_the_next_cursor_of_the_sequence_list_still_opens_the_next_page(): void
    {
        // The factory picks a random status, and live sequences sort first.
        Sequence::factory()->for($this->user)->create(['name' => 'Alpha', 'status' => SequenceStatus::Draft]);
        Sequence::factory()->for($this->user)->create(['name' => 'Beta', 'status' => SequenceStatus::Draft]);

        $first = $this->getJson('/api/v1/sequences?per_page=1')->assertOk();

        $this->getJson('/api/v1/sequences?per_page=1&cursor='.$first->json('meta.next_cursor'))
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Beta');
    }

    public function test_the_next_cursor_of_the_email_log_list_still_opens_the_next_page(): void
    {
        EmailLog::factory()->create(['client_id' => $this->user->client_id, 'logged_at' => now()->subMinute()]);
        EmailLog::factory()->create(['client_id' => $this->user->client_id, 'logged_at' => now()]);

        $first = $this->getJson('/api/v1/email-logs?per_page=1')->assertOk();

        $this->getJson('/api/v1/email-logs?per_page=1&cursor='.$first->json('meta.next_cursor'))
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    /**
     * Many logs share one logged_at second, for example the logs of one bulk
     * send. Each page must continue after the last log of the page before.
     */
    public function test_every_page_of_the_email_log_list_returns_each_log_once_when_logs_share_a_time(): void
    {
        $now = now()->startOfSecond();
        $older = EmailLog::factory()->count(2)->create(['client_id' => $this->user->client_id, 'logged_at' => $now->copy()->subMinute()]);
        $newer = EmailLog::factory()->count(5)->create(['client_id' => $this->user->client_id, 'logged_at' => $now]);

        $ids = [];
        $uri = '/api/v1/email-logs?per_page=2';

        for ($page = 0; $page < 10 && $uri !== null; $page++) {
            $response = $this->getJson($uri)->assertOk();
            $ids = [...$ids, ...$response->json('data.*.id')];
            $cursor = $response->json('meta.next_cursor');
            $uri = $cursor === null ? null : '/api/v1/email-logs?per_page=2&cursor='.$cursor;
        }

        $this->assertSame([
            ...$newer->pluck('id')->sortDesc()->values()->all(),
            ...$older->pluck('id')->sortDesc()->values()->all(),
        ], $ids);
    }

    public function test_the_next_cursor_of_the_project_list_still_opens_the_next_page(): void
    {
        $this->postJson('/api/v1/projects', ['name' => 'Alpha'])->assertCreated();
        $this->postJson('/api/v1/projects', ['name' => 'Beta'])->assertCreated();

        $first = $this->getJson('/api/v1/projects?per_page=1')->assertOk();

        $this->getJson('/api/v1/projects?per_page=1&cursor='.$first->json('meta.next_cursor'))
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }
}

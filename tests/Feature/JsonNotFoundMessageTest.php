<?php

namespace Tests\Feature;

use App\Models\Newsletter;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A dashboard request that asks for JSON gets a 404 message that names the
 * record, not the PHP model class.
 */
class JsonNotFoundMessageTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function missingRecords(): array
    {
        return [
            'newsletter' => ['GET', '/newsletters/9999', 'No newsletter with ID 9999 exists in this account.'],
            'segment' => ['GET', '/segments/9999', 'No segment with ID 9999 exists in this account.'],
            'list' => ['GET', '/lists/9999', 'No list with ID 9999 exists in this account.'],
            'team member' => ['PATCH', '/settings/team/invite', 'No user with ID invite exists in this account.'],
        ];
    }

    #[DataProvider('missingRecords')]
    public function test_a_missing_record_gets_a_404_message_with_no_class_name(string $method, string $uri, string $message): void
    {
        $response = $this->actingAs(User::factory()->create())->json($method, $uri);

        $response->assertNotFound()
            ->assertExactJson(['message' => $message]);
        $this->assertStringNotContainsString('App\\\\Models', $response->getContent());
    }

    public function test_a_missing_record_with_no_id_gets_a_message_with_no_empty_id(): void
    {
        Route::get('/_test/missing-newsletter', function (): never {
            throw (new ModelNotFoundException)->setModel(Newsletter::class);
        });

        $response = $this->getJson('/_test/missing-newsletter');

        $response->assertNotFound()
            ->assertExactJson(['message' => 'The newsletter was not found.']);
    }

    public function test_a_missing_record_on_an_html_page_still_gets_the_404_page(): void
    {
        $response = $this->actingAs(User::factory()->create())->get('/newsletters/9999');

        $response->assertNotFound();
        $this->assertStringNotContainsString('App\\Models', $response->getContent());
    }
}

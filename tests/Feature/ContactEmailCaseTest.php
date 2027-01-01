<?php

namespace Tests\Feature;

use App\Jobs\ProcessContactImportBatchJob;
use App\Mcp\Servers\ByoMailerServer;
use App\Mcp\Tools\BulkUpdateContactsTool;
use App\Mcp\Tools\CreateContactTool;
use App\Mcp\Tools\FindContactTool;
use App\Models\BlacklistedEmail;
use App\Models\Contact;
use App\Models\ContactImport;
use App\Models\MailList;
use App\Models\User;
use App\Services\ContactFilterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * `case1@example.com` and `Case1@example.com` are one person. Each way to add
 * or find a contact ignores the letter case of the email. MySQL and MariaDB
 * compare text with no letter case, and SQLite does not, so this test must
 * run on each of them.
 */
class ContactEmailCaseTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private MailList $list;

    private Contact $contact;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->actingAsTenant($this->user->client_id);
        $this->list = MailList::factory()->for($this->user)->create(['opt_in_enabled' => false]);
        $this->contact = Contact::factory()->for($this->user)->create([
            'email' => 'Case1@Example.com',
            'unsubscribed_at' => now(),
            'unsubscribed_by_contact' => true,
        ]);
    }

    public function test_the_api_uses_the_contact_that_has_the_email_in_another_letter_case(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson("/api/v1/lists/{$this->list->id}/contacts", ['email' => 'case1@example.com', 'name' => 'Ada'])
            ->assertOk()
            ->assertJsonPath('data.id', $this->contact->id)
            ->assertJsonPath('data.email', 'Case1@Example.com');

        $this->assertOneUnsubscribedContact();
    }

    public function test_the_api_refuses_an_email_that_is_not_a_text(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson("/api/v1/lists/{$this->list->id}/contacts", ['email' => ['case1@example.com']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    }

    public function test_the_api_update_refuses_the_email_of_another_contact_in_another_letter_case(): void
    {
        $other = Contact::factory()->for($this->user)->create(['email' => 'other@example.com']);
        Sanctum::actingAs($this->user, ['*']);

        $this->patchJson("/api/v1/contacts/{$other->id}", ['email' => 'CASE1@example.com'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        $this->assertSame('other@example.com', $other->fresh()->email);
    }

    public function test_the_api_update_can_change_the_letter_case_of_the_same_contact(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        $this->patchJson("/api/v1/contacts/{$this->contact->id}", ['email' => 'case1@example.com'])
            ->assertOk()
            ->assertJsonPath('data.email', 'case1@example.com');
    }

    public function test_the_api_email_filter_ignores_the_letter_case(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        $this->getJson('/api/v1/contacts?include_unsubscribed=1&email=case1@example.com')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->contact->id)
            ->assertJsonMissingPath('data.0.email_key');
    }

    public function test_the_dashboard_refuses_the_email_in_another_letter_case(): void
    {
        $other = Contact::factory()->for($this->user)->create(['email' => 'other@example.com']);

        $this->actingAs($this->user)->post(route('contacts.store'), ['email' => 'case1@example.com'])
            ->assertSessionHasErrors(['email' => 'A contact with this email already exists.']);
        $this->actingAs($this->user)->patch(route('contacts.update', $other), ['email' => 'case1@example.com'])
            ->assertSessionHasErrors(['email' => 'A contact with this email already exists.']);

        $this->assertOneUnsubscribedContact();
    }

    public function test_the_mcp_tools_find_the_contact_in_another_letter_case(): void
    {
        ByoMailerServer::actingAs($this->user)->tool(CreateContactTool::class, ['email' => 'case1@example.com'])
            ->assertOk()
            ->assertSee('"created":false');
        ByoMailerServer::actingAs($this->user)->tool(FindContactTool::class, ['email' => 'case1@example.com'])
            ->assertOk()
            ->assertSee('Case1@Example.com');
        ByoMailerServer::actingAs($this->user)->tool(BulkUpdateContactsTool::class, [
            'contacts' => [['email' => 'case1@example.com', 'name' => 'Grace']],
        ])->assertOk();

        $this->assertSame('Grace', $this->contact->fresh()->name);
        $this->assertOneUnsubscribedContact();
    }

    public function test_the_import_uses_the_contact_that_has_the_email_in_another_letter_case(): void
    {
        $contactImport = ContactImport::factory()->processing()->for($this->user)->for($this->list, 'mailList')
            ->create(['total_count' => 2, 'processed_count' => 0, 'skipped_count' => 0]);
        $rows = array_map(
            fn (string $email): array => ['email' => $email, 'name' => null, 'tags' => null, 'attributes' => []],
            ['case1@example.com', 'CASE1@EXAMPLE.COM'],
        );

        [$job] = (new ProcessContactImportBatchJob($this->user, $this->list, $contactImport, $rows))->withFakeBatch();
        app()->call([$job, 'handle']);

        $this->assertOneUnsubscribedContact();
    }

    /**
     * The suppression list has the email in lowercase.
     */
    public function test_a_suppressed_address_gets_no_mail_when_the_contact_has_capital_letters(): void
    {
        $contact = Contact::factory()->for($this->user)->create(['email' => 'Bounced@Example.com']);
        BlacklistedEmail::factory()->for($this->user)->create(['email' => 'bounced@example.com']);
        $filters = app(ContactFilterService::class);

        $this->assertSame(0, $filters->recipientCount($this->user->client_id, []));
        $this->assertTrue($filters->isBlacklisted($contact->email, $this->user->client_id));
    }

    private function assertOneUnsubscribedContact(): void
    {
        $contact = Contact::withoutGlobalScopes()
            ->get()
            ->filter(fn (Contact $contact): bool => strtolower($contact->email) === 'case1@example.com')
            ->sole();

        $this->assertTrue($contact->is($this->contact));
        $this->assertSame('Case1@Example.com', $contact->email);
        $this->assertNotNull($contact->unsubscribed_at);
    }
}

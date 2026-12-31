<?php

namespace Tests\Feature\Api;

use App\Enums\IdentityStatus;
use App\Models\Contact;
use App\Models\ContactMail;
use App\Models\ContactMailClick;
use App\Models\EmailIdentity;
use App\Models\EmailLog;
use App\Models\EmailTemplate;
use App\Models\MailList;
use App\Models\Newsletter;
use App\Models\Project;
use App\Models\Sequence;
use App\Models\SequenceStep;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A client that follows `links.next` gets each record of the filter one time,
 * and no other record. Each API list with pages is in `lists()`.
 */
class PageLinksApiTest extends TestCase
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
     * The key is the controller. The method makes three or more records that
     * match and one that does not, when the list has a filter. It returns the
     * URL and the ids that match.
     *
     * @return array<string, array{0: string}>
     */
    public static function lists(): array
    {
        return [
            'ContactController' => ['contacts'],
            'EmailIdentityController' => ['emailIdentities'],
            'EmailLogController' => ['emailLogs'],
            'EmailTemplateController' => ['emailTemplates'],
            'MailListController' => ['mailLists'],
            'NewsletterController' => ['newsletters'],
            'NewsletterLinkContactController' => ['newsletterLinkContacts'],
            'ProjectController' => ['projects'],
            'SequenceController' => ['sequences'],
            'SequenceStepLinkContactController' => ['sequenceStepLinkContacts'],
            'VisualAutomationController' => ['visualAutomations'],
            'WebhookEndpointController' => ['webhookEndpoints'],
            'WebhookEndpointDeliveryController' => ['webhookDeliveries'],
        ];
    }

    #[DataProvider('lists')]
    public function test_the_next_link_keeps_the_filters_and_the_page_size(string $list): void
    {
        [$url, $expected] = $this->{$list}();
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $found = [];
        $pages = 0;

        while ($url !== null) {
            $response = $this->getJson($url)->assertOk()->assertJsonCount(1, 'data');
            $found[] = $response->json('data.0.id') ?? $response->json('data.0.contact_id');
            $url = $response->json('links.next');
            $this->assertLessThanOrEqual(count($expected), ++$pages, 'The list has more pages than records.');

            if ($url !== null) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $next);
                unset($next['cursor']);
                $this->assertEquals($query, $next);
            }
        }

        $this->assertEqualsCanonicalizing($expected, $found);
    }

    public function test_the_previous_page_of_the_email_logs_has_the_same_records(): void
    {
        EmailLog::factory()->count(5)->create(['client_id' => $this->user->client_id, 'logged_at' => now()]);

        $first = $this->getJson('/api/v1/email-logs?per_page=2');
        $second = $this->getJson($first->json('links.next'));

        $this->assertSame($first->json('data'), $this->getJson($second->json('links.prev'))->assertOk()->json('data'));
    }

    public function test_the_previous_link_keeps_the_filters_and_the_page_size(): void
    {
        [$url] = $this->contacts();

        $previous = $this->getJson($this->getJson($url)->json('links.next'))->json('links.prev');

        $this->assertStringContainsString('per_page=1', $previous);
        $this->assertStringContainsString('lists', $previous);
    }

    public function test_each_api_list_with_pages_is_in_this_test(): void
    {
        $controllers = collect(File::allFiles(app_path('Http/Controllers/Api')))
            ->filter(fn ($file): bool => preg_match('/aginate\(/', $file->getContents()) === 1)
            ->map(fn ($file): string => $file->getFilenameWithoutExtension())
            ->values();

        $this->assertEqualsCanonicalizing(array_keys(self::lists()), $controllers->all());
    }

    /** @return array{0: string, 1: array<int, int>} */
    private function contacts(): array
    {
        $list = MailList::factory()->for($this->user)->create();
        $contacts = Contact::factory()->for($this->user)->count(3)->create();
        $contacts->each(fn (Contact $contact) => $contact->lists()->attach($list));
        Contact::factory()->for($this->user)->create();

        return ["/api/v1/contacts?per_page=1&lists[]={$list->id}", $contacts->modelKeys()];
    }

    /** @return array{0: string, 1: array<int, int>} */
    private function emailIdentities(): array
    {
        $identities = EmailIdentity::factory()->for($this->user)->count(3)->create(['identity_status' => IdentityStatus::Verified]);
        EmailIdentity::factory()->for($this->user)->create(['identity_status' => IdentityStatus::Pending]);

        return ['/api/v1/email-identities?per_page=1&identity_status='.IdentityStatus::Verified->value, $identities->modelKeys()];
    }

    /** @return array{0: string, 1: array<int, int>} */
    private function emailLogs(): array
    {
        $at = ['client_id' => $this->user->client_id, 'logged_at' => '2026-12-01 10:00:00'];
        $logs = EmailLog::factory()->count(3)->create(['status' => 'failed', ...$at]);
        EmailLog::factory()->create(['status' => 'success', ...$at]);

        return ['/api/v1/email-logs?per_page=1&status=failed', $logs->modelKeys()];
    }

    /** @return array{0: string, 1: array<int, int>} */
    private function emailTemplates(): array
    {
        $templates = EmailTemplate::factory()->for($this->user)->count(3)->create(['archived_at' => now()]);
        EmailTemplate::factory()->for($this->user)->create(['archived_at' => null]);

        return ['/api/v1/email-templates?per_page=1&archived=1', $templates->modelKeys()];
    }

    /** @return array{0: string, 1: array<int, int>} */
    private function mailLists(): array
    {
        return ['/api/v1/lists?per_page=1', MailList::factory()->for($this->user)->count(3)->create()->modelKeys()];
    }

    /** @return array{0: string, 1: array<int, int>} */
    private function newsletters(): array
    {
        $newsletters = Newsletter::factory()->for($this->user)->count(3)->create(['title' => 'Spring sale']);
        Newsletter::factory()->for($this->user)->create(['title' => 'Winter']);

        return ['/api/v1/newsletters?per_page=1&search=Spring+sale', $newsletters->modelKeys()];
    }

    /** @return array{0: string, 1: array<int, int>} */
    private function newsletterLinkContacts(): array
    {
        $newsletter = Newsletter::factory()->for($this->user)->create();

        return ["/api/v1/newsletters/{$newsletter->id}/links/contacts?per_page=1&link=name:sale", $this->clickers($newsletter)];
    }

    /** @return array{0: string, 1: array<int, int>} */
    private function projects(): array
    {
        return ['/api/v1/projects?per_page=1', Project::factory()->for($this->user)->count(3)->create()->modelKeys()];
    }

    /**
     * Live sequences come first, and two sequences can have the same name.
     *
     * @return array{0: string, 1: array<int, int>}
     */
    private function sequences(): array
    {
        $sequences = collect([['Welcome B', 'live'], ['Welcome A', 'draft'], ['Welcome A', 'draft'], ['Welcome C', 'live'], ['Welcome C', 'draft']])
            ->map(fn (array $row): int => Sequence::factory()->for($this->user)->create(['name' => $row[0], 'status' => $row[1]])->id);
        Sequence::factory()->for($this->user)->create(['name' => 'Other']);

        return ['/api/v1/sequences?per_page=1&search=Welcome', $sequences->all()];
    }

    /** @return array{0: string, 1: array<int, int>} */
    private function sequenceStepLinkContacts(): array
    {
        $step = SequenceStep::factory()->for(Sequence::factory()->for($this->user))->create();

        return ["/api/v1/sequences/{$step->sequence_id}/steps/{$step->id}/links/contacts?per_page=1&link=name:sale", $this->clickers($step)];
    }

    /** @return array{0: string, 1: array<int, int>} */
    private function visualAutomations(): array
    {
        $automations = VisualAutomation::factory()->for($this->user)->count(3)->create(['status' => 'live']);
        VisualAutomation::factory()->for($this->user)->create(['status' => 'draft']);

        return ['/api/v1/visual-automations?per_page=1&status=live', $automations->modelKeys()];
    }

    /** @return array{0: string, 1: array<int, int>} */
    private function webhookEndpoints(): array
    {
        return ['/api/v1/webhook-endpoints?per_page=1', WebhookEndpoint::factory()->for($this->user)->count(3)->create()->modelKeys()];
    }

    /** @return array{0: string, 1: array<int, int>} */
    private function webhookDeliveries(): array
    {
        $endpoint = WebhookEndpoint::factory()->for($this->user)->create();
        $deliveries = WebhookDelivery::factory()->for($endpoint, 'endpoint')->count(3)->create();

        return ["/api/v1/webhook-endpoints/{$endpoint->id}/deliveries?per_page=1", $deliveries->modelKeys()];
    }

    /**
     * Three contacts click the link `sale`, and one clicks another link.
     *
     * @return array<int, int>
     */
    private function clickers(Newsletter|SequenceStep $mailable): array
    {
        return collect(['sale', 'sale', 'sale', 'other'])
            ->map(function (string $link) use ($mailable): ?int {
                $contact = Contact::factory()->for($this->user)->create();
                $mail = ContactMail::factory()->create([
                    'client_id' => $this->user->client_id,
                    'contact_id' => $contact->id,
                    'mailable_type' => $mailable::class,
                    'mailable_id' => $mailable->id,
                ]);
                ContactMailClick::factory()->create(['contact_mail_id' => $mail->id, 'contact_id' => $contact->id, 'link_name' => $link]);

                return $link === 'sale' ? $contact->id : null;
            })
            ->filter()
            ->values()
            ->all();
    }
}

<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Mcp\Servers\ByoMailerServer;
use App\Mcp\Tools\ContactMailDetailsTool;
use App\Models\Contact;
use App\Models\ContactMail;
use App\Models\ContactMailClick;
use App\Models\EmailLog;
use App\Models\Newsletter;
use App\Models\Sequence;
use App\Models\SequenceStep;
use App\Models\User;
use App\Services\LinkClickReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The uuid of a contact mail opens the subscription pages of the contact. A
 * person with the uuid can subscribe the contact again, so no team member
 * can read it.
 */
class ContactLinkPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private User $viewer;

    private Contact $contact;

    private SequenceStep $step;

    private ContactMail $mail;

    protected function setUp(): void
    {
        parent::setUp();

        $author = User::factory()->create();
        $this->actingAsTenant($author->client_id);
        $this->viewer = User::factory()->for($author->client)->create(['role' => UserRole::Viewer]);
        $this->step = SequenceStep::factory()->for(Sequence::factory()->for($author))->create();
        $this->contact = Contact::factory()->for($author)->create([
            'unsubscribed_at' => now(),
            'unsubscribed_by_contact' => true,
        ]);
        $this->mail = ContactMail::factory()->for($this->contact)->forSequenceStep($this->step)->clicked()->create();
        $this->mail->update(['template_data' => [
            'name' => 'Ada',
            'unsubscribe_url' => $this->mail->unsubscribe_link,
            'preferences_url' => $this->mail->preferences_link,
        ]]);
        ContactMailClick::factory()->for($this->mail)->for($this->contact)->create([
            'link' => $this->mail->unsubscribe_link,
        ]);
    }

    public function test_the_page_of_a_mail_hides_the_personal_links(): void
    {
        $this->actingAs($this->viewer)
            ->get(route('contact-mails.show', $this->mail->id))
            ->assertOk()
            ->assertDontSee($this->mail->uuid)
            ->assertInertia(fn (Assert $page) => $page
                ->where('mail.template_data.name', 'Ada')
                ->where('mail.template_data.unsubscribe_url', url('/unsubscribe/[hidden]')));
    }

    public function test_the_page_of_a_contact_hides_the_personal_links(): void
    {
        $this->actingAs($this->viewer)
            ->get(route('contacts.show', $this->contact->id))
            ->assertInertia(fn (Assert $page) => $page
                ->loadDeferredProps(fn (Assert $reload) => $reload
                    ->has('mails', 1)
                    ->where('mails', fn ($mails): bool => ! str_contains(json_encode($mails), $this->mail->uuid))));
    }

    public function test_the_clicked_links_of_a_step_hide_the_personal_links(): void
    {
        $this->actingAs($this->viewer)
            ->get(route('sequences.steps.contacts.index', [
                'sequence' => $this->step->sequence_id,
                'sequenceStep' => $this->step->id,
                'filter' => 'clicked',
            ]))
            ->assertOk()
            ->assertDontSee($this->mail->uuid)
            ->assertInertia(fn (Assert $page) => $page
                ->where('contacts.data.0.latest_click.url', url('/unsubscribe/[hidden]')));
    }

    public function test_the_mcp_details_of_a_mail_hide_the_personal_links(): void
    {
        ByoMailerServer::actingAs($this->viewer)
            ->tool(ContactMailDetailsTool::class, ['contact_mail_id' => $this->mail->id])
            ->assertOk()
            ->assertSee('Ada')
            ->assertSee('[hidden]')
            ->assertDontSee($this->mail->uuid);
    }

    public function test_the_step_export_hides_the_personal_links(): void
    {
        $this->step->message->update([
            'text_content' => 'Hi {{ name }}: {{ unsubscribe_url }} {{ preferences_url }}',
        ]);

        $csv = $this->actingAs($this->viewer)
            ->get(route('sequences.steps.contact-mails.export', [
                'sequence' => $this->step->sequence_id,
                'sequenceStep' => $this->step->id,
            ]))
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString('Hi Ada: ', $csv);
        $this->assertStringNotContainsString($this->mail->uuid, $csv);
    }

    public function test_the_newsletter_export_hides_the_personal_links(): void
    {
        $newsletter = Newsletter::factory()->for($this->contact->user)->create();
        $newsletter->message->update(['text_content' => 'Leave: {{ unsubscribe_url }}']);
        $mail = ContactMail::factory()->for($this->contact)->forNewsletter($newsletter)->create();

        $csv = $this->actingAs($this->viewer)
            ->get(route('newsletters.export', $newsletter->id))
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString('Leave: ', $csv);
        $this->assertStringNotContainsString($mail->uuid, $csv);
    }

    public function test_the_link_report_hides_a_personal_link_inside_another_url(): void
    {
        $wrapped = 'https://go.example.com/?to='.urlencode($this->mail->unsubscribe_link);
        ContactMailClick::factory()->for($this->mail)->for($this->contact)->create(['link' => $wrapped]);

        $report = app(LinkClickReport::class);
        $links = $report->summary($this->step)['links'];

        $this->assertStringNotContainsString($this->mail->uuid, json_encode($links));

        foreach ($links as $link) {
            $this->assertSame([$this->mail->id], $report->clickers($this->step, $link['key'])->pluck('id')->all());
        }
    }

    /**
     * @return array<string, array{callable(ContactMail): array<string, mixed>}>
     */
    public static function emailLogPayloads(): array
    {
        return [
            'raw message' => [fn (ContactMail $mail): array => ['request_payload' => [
                'Source' => 'sender@example.com',
                'RawMessage' => ['Data' => 'Unsubscribe: '.chunk_split($mail->unsubscribe_link, 50, "=\r\n")],
                'Tags' => [['Name' => 'contact_mail_uuid', 'Value' => $mail->uuid]],
            ]]],
            'failed bulk send' => [fn (ContactMail $mail): array => ['request_payload' => [
                'BulkEmailEntries' => [[
                    'ReplacementEmailContent' => ['ReplacementTemplate' => [
                        'ReplacementTemplateData' => json_encode(['preferences_url' => $mail->preferences_link]),
                    ]],
                    'ReplacementTags' => [['Name' => 'contact_mail_uuid', 'Value' => $mail->uuid]],
                    'ReplacementHeaders' => [['Name' => 'List-Unsubscribe', 'Value' => "<{$mail->one_click_unsubscribe_link}>"]],
                ]],
            ]]],
            'click event' => [fn (ContactMail $mail): array => ['sns_payload' => [
                'eventType' => 'Click',
                'click' => ['link' => $mail->preferences_link],
                'mail' => ['tags' => ['contact_mail_uuid' => [$mail->uuid]]],
            ]]],
            'old event with the mail headers' => [fn (ContactMail $mail): array => ['sns_payload' => [
                'eventType' => 'Delivery',
                'mail' => ['headers' => [
                    ['name' => 'X-Metadata-contact_mail_uuid', 'value' => $mail->uuid],
                    ['name' => 'List-Unsubscribe', 'value' => "<{$mail->one_click_unsubscribe_link}>"],
                ]],
            ]]],
        ];
    }

    /**
     * @param  callable(ContactMail): array<string, mixed>  $payload
     */
    #[DataProvider('emailLogPayloads')]
    public function test_the_email_log_hides_the_personal_links(callable $payload): void
    {
        $log = EmailLog::factory()->create(['client_id' => $this->viewer->client_id, ...$payload($this->mail)]);
        $start = substr($this->mail->uuid, 0, 13);
        $end = substr($this->mail->uuid, -12);

        $pages = [
            $this->actingAs($this->viewer)->get(route('email-logs.show', $log)),
            $this->actingAs($this->viewer)->get(route('email-logs.index')),
        ];
        Sanctum::actingAs($this->viewer, ['read']);
        $pages[] = $this->getJson("/api/v1/email-logs/{$log->id}");
        $pages[] = $this->getJson('/api/v1/email-logs');

        foreach ($pages as $page) {
            $page->assertOk()->assertSee('[hidden]')->assertDontSee($start)->assertDontSee($end);
        }
    }

    public function test_the_email_log_keeps_the_other_data(): void
    {
        $payload = [
            'eventType' => 'Click',
            'click' => ['link' => 'https://example.com/pricing/0b5f9e1c-6a8f-4f53-9a43-3c1f3d9a2b11'],
            'mail' => ['messageId' => '0100019a-0b5f9e1c-6a8f-4f53-9a43-3c1f3d9a2b11-000000', 'tags' => ['client_id' => ['7']]],
        ];
        $log = EmailLog::factory()->create(['client_id' => $this->viewer->client_id, 'sns_payload' => $payload]);
        Sanctum::actingAs($this->viewer, ['read']);

        $shown = $this->getJson("/api/v1/email-logs/{$log->id}")->assertOk()->json('data.sns_payload');

        // MySQL does not keep the order of the keys in a JSON column.
        $this->assertSame(Arr::sortRecursive($payload), Arr::sortRecursive($shown));
    }

    public function test_the_links_of_the_contact_in_a_sent_mail_still_work(): void
    {
        $data = $this->mail->fresh()->template_data;

        $this->get($data['unsubscribe_url'])->assertOk();
        $this->get($data['preferences_url'])->assertOk();
        $this->post(route('contact-mails.resubscribe', $this->mail->uuid))->assertOk();

        $this->assertNull($this->contact->fresh()->unsubscribed_at);
    }
}

<?php

namespace Tests\Feature;

use App\Mail\NewsletterMail;
use App\Mail\OptInMail;
use App\Models\Contact;
use App\Models\ContactMail;
use App\Models\EmailIdentity;
use App\Models\Newsletter;
use App\Models\User;
use App\Services\SesBulkEmailService;
use App\Services\SesClientManager;
use App\Services\SesCredentials;
use App\Services\SesTenantService;
use App\Support\EmailHtmlCleaner;
use Aws\Result;
use Aws\SesV2\SesV2Client;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\TestCase;

/**
 * The mailer path and the SES bulk path wrap the content in one HTML document.
 */
class EmailHtmlShellTest extends TestCase
{
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;

    public function test_newsletter_mail_wraps_content_in_the_mobile_ready_document(): void
    {
        $contactMail = $this->makeContactMail('<p>Hello there</p>', 'Read this first');

        $html = (new NewsletterMail($contactMail))->render();

        $this->assertDocumentShell($html);
        $this->assertStringContainsString('<p>Hello there</p>', $html);
        $this->assertStringContainsString('Read this first', $html);
    }

    public function test_opt_in_mail_uses_the_same_document(): void
    {
        $contactMail = $this->makeContactMail('<p>Please confirm</p>');

        $html = (new OptInMail($contactMail))->render();

        $this->assertDocumentShell($html);
        $this->assertStringContainsString('<p>Please confirm</p>', $html);
    }

    public function test_ses_template_uses_the_same_document_and_keeps_placeholders_raw(): void
    {
        $contactMail = $this->makeContactMail(
            '<p>Hi {{ name }}</p><img src="https://example.com/a.png" alt="A"><a href="{{ unsubscribe_url }}">Unsubscribe</a>',
            'Preview & more',
        );
        $newsletter = $contactMail->mailable;
        $newsletter->message()->update(['subject' => 'Deals for {{ name }} & you']);
        $newsletter->refresh();

        $html = $this->captureSesTemplateHtml($newsletter, $contactMail->contact->user);

        $this->assertDocumentShell($html);
        $this->assertStringContainsString('<title>Deals for {{ name }} &amp; you</title>', $html);
        $this->assertStringContainsString('Preview &amp; more', $html);
        $this->assertStringContainsString('<p>Hi {{ name }}</p>', $html);
        $this->assertStringContainsString('href="{{ unsubscribe_url }}"', $html);
    }

    public function test_preheader_is_the_first_element_of_the_body(): void
    {
        $contactMail = $this->makeContactMail('<p>Body</p>', 'Snippet text');

        $html = (new NewsletterMail($contactMail))->render();

        $body = substr($html, (int) strpos($html, '<body'));

        $this->assertLessThan(strpos($body, 'max-width:640px'), strpos($body, 'Snippet text'));
    }

    public function test_the_document_sets_the_base_style_that_the_cleaner_removes(): void
    {
        $html = (new NewsletterMail($this->makeContactMail('<p>Body</p>')))->render();

        foreach (EmailHtmlCleaner::BASE_STYLE as $property => $value) {
            $this->assertStringContainsString("{$property}:{$value};", $html);
        }
    }

    public function test_both_send_paths_clean_the_slot_and_the_repeated_styles(): void
    {
        $style = 'font-family: Arial, Helvetica, sans-serif; font-size: 16px; color: #1f2937; margin-top: 0; margin-bottom: 16px';
        $contactMail = $this->makeContactMail("<p style=\"{$style}\"><div data-slot=\"content\"><p style=\"{$style}\">Hello</p></div></p><hr>");
        $user = $contactMail->contact->user;

        foreach ([
            (new NewsletterMail($contactMail))->render(),
            $this->captureSesTemplateHtml($contactMail->mailable, $user),
        ] as $html) {
            $this->assertMatchesRegularExpression('/color:#1f2937;">\s*<p style="margin: 0 0 16px">Hello<\/p><hr>\s*<\/div>/', $html);
        }
    }

    public function test_the_plain_part_has_no_html_entities(): void
    {
        $contactMail = $this->makeContactMail('<p>It\'s <a href="https://example.com/?a=1&amp;b=2">here</a> & "now"</p>');
        $contactMail->mailable->message()->update(['text_content' => null]);
        $contactMail->refresh();

        (new NewsletterMail($contactMail))->assertSeeInText('It\'s here (https://example.com/?a=1&b=2) & "now"', false);
    }

    private function assertDocumentShell(string $html): void
    {
        $this->assertStringContainsString('<meta name="viewport" content="width=device-width, initial-scale=1">', $html);
        $this->assertStringContainsString('<meta name="color-scheme" content="light">', $html);
        $this->assertStringContainsString('img { max-width: 100%; height: auto; }', $html);
        $this->assertStringContainsString('max-width:640px;margin:0 auto', $html);
        $this->assertStringContainsString('line-height:1.5', $html);
        $this->assertStringContainsString('<!--[if mso]><table role="presentation" width="640"', $html);
    }

    private function captureSesTemplateHtml(Newsletter $newsletter, User $user): string
    {
        $capturedPayload = null;

        $client = Mockery::mock(SesV2Client::class);
        $client->shouldReceive('createEmailTemplate')
            ->once()
            ->withArgs(function (array $payload) use (&$capturedPayload): bool {
                $capturedPayload = $payload;

                return true;
            })
            ->andReturn(new Result([]));

        $clients = Mockery::mock(SesClientManager::class);
        $clients->shouldReceive('v2ClientFor')->andReturn($client);

        (new SesBulkEmailService($clients, Mockery::mock(SesTenantService::class), app(SesCredentials::class)))
            ->createNewsletterTemplate($newsletter, $user);

        return $capturedPayload['TemplateContent']['Html'];
    }

    private function makeContactMail(string $htmlContent, ?string $previewText = null): ContactMail
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $identity = EmailIdentity::factory()->for($user)->create();

        $newsletter = Newsletter::factory()->for($user)->create();
        $newsletter->message()->update([
            'email_identity_id' => $identity->id,
            'from_email' => $identity->email,
            'from_name' => $identity->name,
            'subject' => 'Hi',
            'preview_text' => $previewText,
            'html_content' => $htmlContent,
        ]);

        $contact = Contact::factory()->for($user)->create();

        return ContactMail::create([
            'contact_id' => $contact->id,
            'message_id' => $newsletter->message->id,
            'mailable_type' => Newsletter::class,
            'mailable_id' => $newsletter->id,
            'subject' => 'Hi',
            'from_email' => $identity->email,
            'from_name' => $identity->name,
            'template_data' => [],
            'status' => 'pending',
        ]);
    }
}

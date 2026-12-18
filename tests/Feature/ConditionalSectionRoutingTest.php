<?php

namespace Tests\Feature;

use App\Jobs\SendNewsletterChunkJob;
use App\Models\Block;
use App\Models\Contact;
use App\Models\ContactMail;
use App\Models\EmailIdentity;
use App\Models\EmailTemplate;
use App\Models\Message;
use App\Models\Newsletter;
use App\Models\Tag;
use App\Models\User;
use App\Services\NewsletterTransport;
use App\Support\ContentConditions;
use App\Support\EmailMarkdown;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * A message with a conditional section renders through Liquid on every send
 * (T-026), also old content with a hand-typed section (T-028). A contact
 * without the tag "vip" does not see a VIP section.
 */
class ConditionalSectionRoutingTest extends TestCase
{
    use RefreshDatabase;

    private const VIP_OPEN = '<div data-bm-condition="[{&quot;connector&quot;:&quot;and&quot;,&quot;category&quot;:&quot;tags&quot;,&quot;mode&quot;:&quot;any&quot;,&quot;values&quot;:[&quot;vip&quot;]}]">';

    private User $user;

    private EmailIdentity $identity;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->identity = EmailIdentity::factory()->for($this->user)->create(['configuration_set_name' => 'cs-sections']);
        $this->actingAsTenant($this->user->client_id);

        config(['mail.use_ses_api' => false]);
        Mail::mailer('array')->getSymfonyTransport()->flush();
    }

    public function test_a_section_in_plain_content_is_hidden_in_the_html_and_the_text_part(): void
    {
        $newsletter = $this->newsletter(
            html: '<p>Hi {{ name }}</p>'.self::VIP_OPEN.'<p>VIP code 1234</p></div><p>Bye</p>',
            text: "Hi {{ name }}\nVIP code 1234\nBye",
        );

        $this->assertTrue($newsletter->message->usesLiquid());

        $email = $this->sendTo($newsletter, $this->contact('Bob'));

        $this->assertStringContainsString('<p>Hi Bob</p><p>Bye</p>', (string) $email->getHtmlBody());
        $this->assertStringNotContainsString('VIP code', (string) $email->getHtmlBody());
        $this->assertStringContainsString('Hi Bob', (string) $email->getTextBody());
        $this->assertStringNotContainsString('VIP code', (string) $email->getTextBody());
        $this->assertStringNotContainsStringIgnoringCase('data-bm-condition', (string) $email->getHtmlBody());
    }

    /**
     * A send keeps one Message for each chunk. The message compiles its HTML
     * one time: after the first contact, a changed compile result shows in
     * the next two renders.
     */
    public function test_a_message_compiles_its_html_once_for_three_contacts(): void
    {
        $html = '<p>Hi {{ name }}</p>'.self::VIP_OPEN.'<p>VIP code 1234</p></div>';
        $message = $this->newsletter(html: $html)->message;

        $this->assertSame('<p>Hi Ann</p>', $message->render($html, ['name' => 'Ann']));

        (fn () => $this->compiled[$html] = '<p>Kept {{ name }}</p>')->call($message);

        $this->assertSame('<p>Kept Bob</p>', $message->render($html, ['name' => 'Bob']));
        $this->assertSame('<p>Kept Cy</p>', $message->render($html, ['name' => 'Cy']));
    }

    public function test_a_section_with_invalid_liquid_elsewhere_fails_the_row_and_sends_nothing(): void
    {
        Exceptions::fake();
        $newsletter = $this->newsletter(html: '<p>{% if name %}Hi</p>'.self::VIP_OPEN.'<p>VIP code 1234</p></div>');
        $contact = $this->contact('Bob');

        $this->runChunk($newsletter, $contact);

        $this->assertSame([], $this->sentEmails());
        $this->assertSame('failed', ContactMail::query()->where('contact_id', $contact->id)->value('status'));
        $this->assertSame('Liquid error on line 1. Correct the content and send again.', ContactMail::query()->where('contact_id', $contact->id)->value('failure_reason'));
    }

    public function test_a_section_with_no_close_tag_fails_the_row_with_the_fixed_text(): void
    {
        Exceptions::fake();
        $newsletter = $this->newsletter(html: '<p>Hi</p>'.self::VIP_OPEN.'<p>VIP code 1234</p>');
        $contact = $this->contact('Bob');

        $this->runChunk($newsletter, $contact);

        $this->assertSame([], $this->sentEmails());
        $this->assertSame(
            'A conditional section is not closed. Correct the content and send again.',
            ContactMail::query()->where('contact_id', $contact->id)->value('failure_reason'),
        );
    }

    public function test_a_markdown_section_block_keeps_its_div_and_is_hidden_at_send(): void
    {
        $html = EmailMarkdown::toHtml("Hi {{ name }}\n\n".self::VIP_OPEN."\n\nVIP code 1234\n\n</div>\n\nBye");

        $this->assertNotNull(ContentConditions::parse($html)['sections'][0]['key'] ?? null);

        $email = $this->sendTo($this->newsletter(html: $html), $this->contact('Bob'));

        $this->assertStringContainsString('Hi Bob', (string) $email->getHtmlBody());
        $this->assertStringContainsString('Bye', (string) $email->getHtmlBody());
        $this->assertStringNotContainsString('VIP code', (string) $email->getHtmlBody());
        $this->assertStringNotContainsString('VIP code', (string) $email->getTextBody());
    }

    /**
     * Director decision: a hand-typed section in content saved before the
     * deploy becomes a section after the deploy. The release note says so.
     */
    public function test_a_hand_typed_section_in_old_content_is_hidden_from_a_contact_without_the_tag(): void
    {
        $newsletter = $this->oldNewsletterWithAHandTypedSection();

        $email = $this->sendTo($newsletter, $this->contact('Bob'));

        $this->assertStringContainsString('<p>Hello</p>', (string) $email->getHtmlBody());
        $this->assertStringNotContainsString('Members only', (string) $email->getHtmlBody());
        $this->assertStringNotContainsString('Members only', (string) $email->getTextBody());
    }

    public function test_a_hand_typed_section_in_old_content_shows_to_a_contact_with_the_tag(): void
    {
        $newsletter = $this->oldNewsletterWithAHandTypedSection();

        $email = $this->sendTo($newsletter, $this->vip('Vera'));

        $this->assertStringContainsString('<p>Hello</p>', (string) $email->getHtmlBody());
        $this->assertStringContainsString('Members only: 40% off', (string) $email->getHtmlBody());
        $this->assertStringContainsString('Members only: 40% off', (string) $email->getTextBody());
    }

    /**
     * Blocks refuse a section at save, but a block saved before the deploy
     * can have one. The send expands the block, and the section shows only
     * to a contact who matches it.
     */
    public function test_an_old_block_with_a_section_shows_to_a_vip_and_hides_from_others(): void
    {
        Block::factory()->for($this->user)->create(['name' => 'promo', 'html_content' => self::VIP_OPEN.'<p>VIP code 1234</p></div>']);
        $newsletter = $this->newsletter(html: '<p>Hi {{ name }}</p>{{ block.promo }}');
        $vip = $this->vip('Vera');
        $bob = $this->contact('Bob');

        $this->runChunk($newsletter, $vip, $bob);

        [$toVera, $toBob] = $this->sentEmails();
        $this->assertStringContainsString('<p>Hi Vera</p><p>VIP code 1234</p>', (string) $toVera->getHtmlBody());
        $this->assertStringContainsString('<p>Hi Bob</p>', (string) $toBob->getHtmlBody());
        $this->assertStringNotContainsString('VIP code', (string) $toBob->getHtmlBody());
        $this->assertStringNotContainsString('VIP code', (string) $toBob->getTextBody());
    }

    private function oldNewsletterWithAHandTypedSection(): Newsletter
    {
        $newsletter = $this->newsletter(html: '<p>Hello</p>');
        Message::query()->whereKey($newsletter->message->id)->update([
            'html_content' => "<p>Hello</p>\n<DIV class=\"promo\" data-bm-condition='[{\"category\":\"tags\",\"mode\":\"any\",\"values\":[\"vip\"]}]'>\n<p>Members only: 40% off</p>\n</DIV>",
            'text_content' => "Hello\nMembers only: 40% off",
        ]);

        return $newsletter->fresh();
    }

    private function vip(string $name): Contact
    {
        $contact = $this->contact($name);
        $contact->tags()->attach(Tag::query()->firstOrCreate(['name' => 'vip'], ['user_id' => $this->user->id, 'client_id' => $this->user->client_id]));

        return $contact;
    }

    public function test_a_section_that_is_not_closed_next_to_a_hidden_section_fails_the_row(): void
    {
        Exceptions::fake();
        $newsletter = $this->newsletter(html: '<div data-bm-condition="[{"><p>bad</p></div>'.self::VIP_OPEN.'<p>VIP code 1234</p>');
        $contact = $this->contact('Bob');

        $this->runChunk($newsletter, $contact);

        $this->assertSame([], $this->sentEmails());
        $this->assertSame(
            'A conditional section is not closed. Correct the content and send again.',
            ContactMail::query()->where('contact_id', $contact->id)->value('failure_reason'),
        );
    }

    public function test_a_section_in_the_email_template_is_hidden_at_send(): void
    {
        $template = EmailTemplate::factory()->for($this->user)->create([
            'html_content' => '<p>Header</p>'.self::VIP_OPEN.'<p>VIP code 1234</p></div>{{ content }}',
        ]);
        $newsletter = $this->newsletter(html: '');
        $newsletter->message->forceFill(['email_template_id' => $template->id, 'template_slot_content' => '<p>Hi {{ name }}</p>'])->save();

        $email = $this->sendTo($newsletter->fresh(), $this->contact('Bob'));

        $this->assertStringContainsString('<p>Header</p><p>Hi Bob</p>', (string) $email->getHtmlBody());
        $this->assertStringNotContainsString('VIP code', (string) $email->getHtmlBody());
        $this->assertStringNotContainsString('VIP code', (string) $email->getTextBody());
    }

    public function test_a_mixed_case_attribute_routes_as_a_section(): void
    {
        $newsletter = $this->newsletter(html: '<p>Hi</p>'.str_replace('data-bm-condition', 'DATA-Bm-Condition', self::VIP_OPEN).'<p>VIP code 1234</p></div>');

        $this->assertTrue($newsletter->message->hasConditionalSections());
        $this->assertTrue($newsletter->message->usesLiquid());

        $email = $this->sendTo($newsletter, $this->contact('Bob'));

        $this->assertStringNotContainsString('VIP code', (string) $email->getHtmlBody());
    }

    /**
     * Only the HTML part has sections. A subject and a preview text are text,
     * so a section-like string in them is not compiled and does not fail.
     */
    public function test_a_section_like_string_in_the_subject_and_the_preview_text_is_not_compiled(): void
    {
        $text = 'Ask for <div data-bm-condition="[]">';
        $newsletter = $this->newsletter(html: '<p>Hi</p>'.self::VIP_OPEN.'<p>VIP code 1234</p></div>');
        $newsletter->message->forceFill(['subject' => $text, 'preview_text' => $text])->save();

        $email = $this->sendTo($newsletter->fresh(), $this->contact('Bob'));

        $this->assertSame($text, $email->getSubject());
        $this->assertStringContainsString(e($text), (string) $email->getHtmlBody());
    }

    private function newsletter(string $html, ?string $text = null): Newsletter
    {
        $newsletter = Newsletter::factory()->for($this->user)->create(['status' => 'queued']);
        $newsletter->message()->update([
            'email_identity_id' => $this->identity->id,
            'from_email' => $this->identity->email,
            'from_name' => 'Section Sender',
            'subject' => 'News',
            'html_content' => $html,
            'text_content' => $text,
        ]);

        return $newsletter->fresh();
    }

    private function contact(string $name): Contact
    {
        return Contact::factory()->for($this->user)->create(['name' => $name]);
    }

    private function sendTo(Newsletter $newsletter, Contact $contact): Email
    {
        $this->runChunk($newsletter, $contact);

        $this->assertSame('sent', ContactMail::query()->where('contact_id', $contact->id)->value('status'));

        $emails = $this->sentEmails();
        $this->assertCount(1, $emails);

        return $emails[0];
    }

    private function runChunk(Newsletter $newsletter, Contact ...$contacts): void
    {
        $message = $newsletter->message->fresh();

        (new SendNewsletterChunkJob(
            newsletter: $newsletter,
            user: $this->user,
            fromEmail: $message->from_email,
            fromName: $message->from_name,
            contactIds: array_map(fn (Contact $contact): int => $contact->id, $contacts),
            templateName: null,
            message: $message,
            tenantName: null,
        ))->handle(app(NewsletterTransport::class));
    }

    /**
     * @return list<Email>
     */
    private function sentEmails(): array
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages()
            ->map(fn (SentMessage $sent): Email => $sent->getOriginalMessage())
            ->values()
            ->all();
    }
}

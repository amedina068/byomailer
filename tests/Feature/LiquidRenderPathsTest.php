<?php

namespace Tests\Feature;

use App\Actions\SendNewsletterTestMail;
use App\Actions\SendSequenceStepTestMail;
use App\Jobs\SendSequenceContactMailJob;
use App\Models\Contact;
use App\Models\ContactMail;
use App\Models\EmailIdentity;
use App\Models\Message;
use App\Models\Newsletter;
use App\Models\Sequence;
use App\Models\SequenceStep;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\SentMessage;
use Tests\TestCase;

/**
 * The sequence step send and the test sends render Liquid content through
 * `Message::render()`, the same as the newsletter send.
 */
class LiquidRenderPathsTest extends TestCase
{
    use RefreshDatabase;

    private const HTML = '<p>{% if vip %}Gold offer{% else %}Basic offer{% endif %} for {{ name }}</p>';

    private User $user;

    private EmailIdentity $identity;

    protected function setUp(): void
    {
        parent::setUp();

        config(['mail.use_ses_api' => false]);
        Mail::mailer('array')->getSymfonyTransport()->flush();
        $this->user = User::factory()->create();
        $this->actingAsTenant($this->user->client_id);
        $this->identity = EmailIdentity::factory()->for($this->user)->create(['configuration_set_name' => 'cs-liquid']);
    }

    public function test_a_live_step_sends_liquid_rendered_to_a_matching_contact(): void
    {
        $contact = Contact::factory()->for($this->user)->create(['name' => 'Ann', 'extra_attributes' => ['vip' => 'yes']]);
        $mail = $this->reservedStepMail($contact, self::HTML);

        $this->runStepJob($mail);

        $this->assertSame('sent', $mail->refresh()->status);
        $this->assertStringContainsString('Gold offer for Ann', $this->sentHtml());
    }

    public function test_a_step_render_error_fails_the_mail_with_the_fixed_text(): void
    {
        $contact = Contact::factory()->for($this->user)->create(['extra_attributes' => ['count' => 0]]);
        $mail = $this->reservedStepMail($contact, '<p>{% if vip %}Gold{% endif %} {{ 10 | divided_by: count }}</p>');

        $this->runStepJob($mail);

        $mail->refresh();
        $this->assertSame('failed', $mail->status);
        $this->assertSame('Liquid error. Correct the content and send again.', $mail->failure_reason);
        $this->assertCount(0, Mail::mailer('array')->getSymfonyTransport()->messages());
    }

    public function test_the_newsletter_test_send_renders_liquid_for_the_test_recipient(): void
    {
        $this->createTestRecipient();
        $newsletter = Newsletter::factory()->for($this->user)->create();
        $this->useLiquid($newsletter->message);

        app(SendNewsletterTestMail::class)->handle($this->user, $newsletter->fresh());

        $this->assertStringContainsString('Gold offer for Tester', $this->sentHtml());
    }

    public function test_the_step_test_send_renders_liquid_for_the_test_recipient(): void
    {
        $this->createTestRecipient();
        $step = SequenceStep::factory()->for(Sequence::factory()->for($this->user))->create();
        $this->useLiquid($step->message);

        app(SendSequenceStepTestMail::class)->handle($this->user, $step->fresh());

        $this->assertStringContainsString('Gold offer for Tester', $this->sentHtml());
    }

    /**
     * A test send goes to the contact with the address of the user.
     */
    private function createTestRecipient(): void
    {
        Contact::factory()->for($this->user)->create([
            'email' => $this->user->email,
            'name' => 'Tester',
            'extra_attributes' => ['vip' => 'yes'],
        ]);
    }

    private function useLiquid(Message $message, string $html = self::HTML): void
    {
        $message->update([
            'email_identity_id' => $this->identity->id,
            'from_email' => $this->identity->email,
            'html_content' => $html,
            'text_content' => null,
        ]);
    }

    private function reservedStepMail(Contact $contact, string $html): ContactMail
    {
        $sequence = Sequence::factory()->for($this->user)->create(['status' => 'live']);
        $step = SequenceStep::factory()->for($sequence)->create(['delay_days' => 0, 'status' => 'live']);
        $this->useLiquid($step->message, $html);
        $contact->syncSequences([$sequence->id], true);

        $mail = ContactMail::query()
            ->where('contact_id', $contact->id)
            ->where('mailable_type', SequenceStep::class)
            ->where('mailable_id', $step->id)
            ->firstOrFail();
        $mail->forceFill(['reserved_at' => now()->startOfSecond()])->save();

        return $mail;
    }

    private function runStepJob(ContactMail $mail): void
    {
        $this->app->call([new SendSequenceContactMailJob($this->user, [$mail->id], $mail->reserved_at), 'handle']);
    }

    private function sentHtml(): string
    {
        /** @var SentMessage $sent */
        $sent = Mail::mailer('array')->getSymfonyTransport()->messages()->sole();

        return (string) $sent->getOriginalMessage()->getHtmlBody();
    }
}

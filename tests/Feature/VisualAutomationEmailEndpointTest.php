<?php

namespace Tests\Feature;

use App\Actions\UpdateVisualAutomation;
use App\Mail\NewsletterMail;
use App\Models\EmailIdentity;
use App\Models\EmailTemplate;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Models\VisualAutomationEmail;
use App\Services\VisualAutomationEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\Concerns\BuildsVisualAutomationEmails;
use Tests\TestCase;

/**
 * The dashboard endpoints of the email of a send_email node, and the email
 * props of the builder and of the report.
 */
class VisualAutomationEmailEndpointTest extends TestCase
{
    use BuildsVisualAutomationEmails;
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;

    public function test_a_save_creates_the_email_of_a_new_node(): void
    {
        ['user' => $user, 'automation' => $automation, 'email' => $existing] = $this->automationWithEmail(VisualAutomation::STATUS_DRAFT);
        $identity = $existing->message->emailIdentity;

        $this->actingAs($user)
            ->from(route('visual-automations.show', $automation))
            ->put(route('visual-automations.emails.update', [$automation, 'action-new']), [
                'subject' => 'Welcome aboard',
                'content' => '<p>Hello {{ name }}</p><p><a href="{{ unsubscribe_url }}">Leave</a></p>',
                'email_identity_id' => $identity->id,
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('visual-automations.show', $automation));

        $email = VisualAutomationEmail::query()->where('node_id', 'action-new')->firstOrFail();
        $this->assertSame($automation->id, $email->visual_automation_id);
        $this->assertSame($automation->client_id, $email->client_id);
        $this->assertSame('Welcome aboard', $email->message->subject);
        $this->assertSame($identity->id, $email->message->email_identity_id);
        $this->assertSame($identity->email, $email->message->from_email);
        $this->assertSame($user->id, $email->message->user_id);
        $this->assertStringContainsString('Hello {{ name }}', $email->message->text_content);
    }

    public function test_a_save_changes_the_email_of_the_node(): void
    {
        ['user' => $user, 'automation' => $automation, 'email' => $email] = $this->automationWithEmail(VisualAutomation::STATUS_DRAFT);

        $this->actingAs($user)
            ->put(route('visual-automations.emails.update', [$automation, 'email-1']), ['subject' => 'New subject', 'content' => '<p>New body</p>'])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, VisualAutomationEmail::query()->count());
        $message = $email->fresh()->message;
        $this->assertSame('New subject', $message->subject);
        $this->assertSame('<p>New body</p>', $message->html_content);
        $this->assertNull($message->email_identity_id);
    }

    public function test_a_save_keeps_the_template_slot(): void
    {
        ['user' => $user, 'automation' => $automation] = $this->automationWithEmail(VisualAutomation::STATUS_DRAFT);
        $template = EmailTemplate::factory()->for($user)->create();

        $this->actingAs($user)
            ->put(route('visual-automations.emails.update', [$automation, 'email-1']), ['content' => '<p>No slot</p>', 'email_template_id' => $template->id])
            ->assertSessionHasErrors('content');
    }

    public function test_a_live_automation_keeps_its_email(): void
    {
        ['user' => $user, 'automation' => $automation, 'email' => $email] = $this->automationWithEmail();
        $subject = $email->message->subject;

        $this->actingAs($user)
            ->put(route('visual-automations.emails.update', [$automation, 'email-1']), ['subject' => 'Changed'])
            ->assertSessionHasErrors(['email' => UpdateVisualAutomation::LIVE_MESSAGE]);

        $this->assertSame($subject, $email->fresh()->message->subject);
    }

    public function test_a_save_refuses_the_sender_of_another_client(): void
    {
        ['user' => $user, 'automation' => $automation] = $this->automationWithEmail(VisualAutomation::STATUS_DRAFT);
        $otherIdentity = EmailIdentity::factory()->for(User::factory())->create();

        $this->actingAs($user)
            ->put(route('visual-automations.emails.update', [$automation, 'email-1']), ['email_identity_id' => $otherIdentity->id])
            ->assertSessionHasErrors('email_identity_id');
    }

    public function test_a_user_cannot_write_the_email_of_another_client(): void
    {
        ['automation' => $automation] = $this->automationWithEmail(VisualAutomation::STATUS_DRAFT);
        $stranger = User::factory()->create();

        $this->actingAs($stranger)
            ->put(route('visual-automations.emails.update', [$automation, 'email-1']), ['subject' => 'Mine now'])
            ->assertNotFound();

        $this->actingAs($stranger)
            ->post(route('visual-automations.emails.test-mail', [$automation, 'email-1']))
            ->assertNotFound();
    }

    public function test_the_test_mail_goes_to_the_user(): void
    {
        ['user' => $user, 'automation' => $automation] = $this->automationWithEmail(VisualAutomation::STATUS_DRAFT);
        $this->fakeEmailSends();

        $this->actingAs($user)
            ->post(route('visual-automations.emails.test-mail', [$automation, 'email-1']))
            ->assertSessionHas('success', 'Test email sent to '.$user->email);

        Mail::assertSent(NewsletterMail::class, fn (NewsletterMail $mail): bool => $mail->hasTo($user->email));
    }

    public function test_the_test_mail_of_a_node_with_no_email_is_not_found(): void
    {
        ['user' => $user, 'automation' => $automation] = $this->automationWithEmail(VisualAutomation::STATUS_DRAFT);

        $this->actingAs($user)
            ->post(route('visual-automations.emails.test-mail', [$automation, 'action-other']))
            ->assertNotFound();
    }

    public function test_the_builder_gets_the_emails_their_numbers_and_the_senders(): void
    {
        ['user' => $user, 'automation' => $automation, 'email' => $email, 'contact' => $contact] = $this->automationWithEmail();
        $this->fakeEmailSends();
        app(VisualAutomationEngine::class)->enroll($automation, $contact);
        app(VisualAutomationEngine::class)->processAllPending();

        $this->actingAs($user)
            ->get(route('visual-automations.show', $automation))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('emails.email-1.id', $email->id)
                ->where('emails.email-1.subject', $email->message->subject)
                ->where('emails.email-1.sender.verified', true)
                ->where('emails.email-1.stats.sent', 1)
                ->has('emailIdentities', 1)
                ->where('emailIdentities.0.id', $email->message->email_identity_id));
    }

    public function test_the_report_shows_the_numbers_of_each_email_node(): void
    {
        ['user' => $user, 'automation' => $automation, 'email' => $email, 'contact' => $contact] = $this->automationWithEmail();
        $this->fakeEmailSends();
        app(VisualAutomationEngine::class)->enroll($automation, $contact);
        app(VisualAutomationEngine::class)->processAllPending();

        $this->actingAs($user)
            ->get(route('visual-automations.contacts.index', $automation))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('emails', 1)
                ->where('emails.0.node_id', 'email-1')
                ->where('emails.0.step', 2)
                ->where('emails.0.email_id', $email->id)
                ->where('emails.0.subject', $email->message->subject)
                ->where('emails.0.stats.sent', 1)
                ->where('emails.0.stats.opened', 0));
    }

    public function test_a_save_refuses_broken_liquid_and_a_broken_section(): void
    {
        ['user' => $user, 'automation' => $automation] = $this->automationWithEmail(VisualAutomation::STATUS_DRAFT);

        foreach (['<p>{% if name %}x</p>', '<div data-bm-condition="broken"><p>x</p></div>'] as $content) {
            $this->actingAs($user)
                ->put(route('visual-automations.emails.update', [$automation, 'email-1']), ['subject' => '{% if %}', 'content' => $content])
                ->assertSessionHasErrors(['subject', 'content']);
        }
    }

    public function test_a_save_keeps_the_broken_liquid_that_an_old_draft_has(): void
    {
        ['user' => $user, 'automation' => $automation, 'email' => $email] = $this->automationWithEmail(VisualAutomation::STATUS_DRAFT);
        $content = '<p>{% 50 off %}</p>';
        $email->message->update(['html_content' => $content]);

        $this->actingAs($user)
            ->put(route('visual-automations.emails.update', [$automation, 'email-1']), ['subject' => 'New', 'content' => $content])
            ->assertSessionHasNoErrors();

        $this->assertSame('New', $email->fresh()->message->subject);
    }
}

<?php

namespace Tests\Feature;

use App\Mail\NewsletterMail;
use App\Models\BlacklistedEmail;
use App\Models\Contact;
use App\Models\ContactMail;
use App\Models\EmailCredential;
use App\Models\Tag;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Models\VisualAutomationContactStep;
use App\Models\VisualAutomationEmail;
use App\Models\VisualAutomationEnrollment;
use App\Services\EmailSendingGate;
use App\Services\SesPermissionChecker;
use App\Services\VisualAutomationEmailSender;
use App\Services\VisualAutomationEngine;
use App\Support\VisualAutomationReentry;
use Aws\Command;
use Aws\Exception\AwsException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\Concerns\BuildsVisualAutomationEmails;
use Tests\TestCase;

class VisualAutomationSendEmailTest extends TestCase
{
    use BuildsVisualAutomationEmails;
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;

    public function test_the_node_sends_the_email_once_and_the_workflow_continues(): void
    {
        ['automation' => $automation, 'email' => $email, 'contact' => $contact, 'tag' => $tag] = $this->automationWithEmail();
        $this->fakeEmailSends();

        $enrollment = $this->engine()->enroll($automation, $contact);
        $this->engine()->processAllPending();

        Mail::assertSent(NewsletterMail::class, fn (NewsletterMail $mail): bool => $mail->hasTo($contact->email));
        Mail::assertSent(NewsletterMail::class, 1);

        $mail = $this->mailOf($enrollment);
        $this->assertSame('sent', $mail->status);
        $this->assertNotNull($mail->sent_at);
        $this->assertNull($mail->reserved_at);
        $this->assertSame($email->message->id, $mail->message_id);
        $this->assertSame($email->message->subject, $mail->subject);
        $this->assertSame($automation->client_id, $mail->client_id);
        $this->assertIsArray($mail->template_data);

        $this->assertTrue($contact->tags()->whereKey($tag->id)->exists());
        $this->assertSame('completed', $enrollment->fresh()->status);
        $this->assertSame('completed', $this->stepOf($enrollment)->status);
    }

    public function test_the_email_has_the_unsubscribe_link_and_the_one_click_header(): void
    {
        ['automation' => $automation, 'email' => $email, 'contact' => $contact] = $this->automationWithEmail();
        $email->message->update(['html_content' => '<p>Hi</p><a href="{{ unsubscribe_url }}">Leave</a>']);
        $this->fakeEmailSends();

        $enrollment = $this->engine()->enroll($automation, $contact);
        $this->engine()->processAllPending();

        $mail = $this->mailOf($enrollment);
        $mailable = new NewsletterMail($mail->fresh());

        $this->assertStringContainsString('/unsubscribe/'.$mail->uuid, $mailable->render());
        $this->assertSame('<'.$mail->one_click_unsubscribe_link.'>', $mailable->headers()->text['List-Unsubscribe']);
    }

    public function test_a_conditional_section_shows_only_to_a_contact_that_matches(): void
    {
        ['user' => $user, 'automation' => $automation, 'email' => $email, 'contact' => $contact] = $this->automationWithEmail();
        $contact->tags()->attach(Tag::factory()->for($user)->create(['name' => 'vip']));
        $other = Contact::factory()->for($user)->create();
        $condition = e((string) json_encode([['connector' => 'and', 'category' => 'tags', 'mode' => 'any', 'values' => ['vip']]]));
        $email->message->update(['html_content' => '<p>Hi</p><div data-bm-condition="'.$condition.'"><p>VIP code</p></div>']);
        $this->fakeEmailSends();

        $enrollments = [$this->engine()->enroll($automation, $contact), $this->engine()->enroll($automation, $other)];
        $this->engine()->processAllPending();

        [$vip, $plain] = array_map(fn ($enrollment): string => (new NewsletterMail($this->mailOf($enrollment)->fresh()))->render(), $enrollments);
        $this->assertStringContainsString('VIP code', $vip);
        $this->assertStringContainsString('Hi', $plain);
        $this->assertStringNotContainsString('VIP code', $plain);
    }

    public function test_a_liquid_tag_alone_in_a_paragraph_leaves_no_empty_paragraph(): void
    {
        ['automation' => $automation, 'email' => $email, 'contact' => $contact] = $this->automationWithEmail();
        $email->message->update(['html_content' => '<p>{% if email %}</p><p>Hello</p><p class="x"> {% endif %} </p>']);
        $this->fakeEmailSends();

        $enrollment = $this->engine()->enroll($automation, $contact);
        $this->engine()->processAllPending();

        $html = (new NewsletterMail($this->mailOf($enrollment)->fresh()))->render();
        $this->assertStringContainsString('<p>Hello</p>', $html);
        $this->assertSame(1, substr_count($html, '<p'));
    }

    public function test_a_step_that_runs_again_does_not_send_a_second_email(): void
    {
        ['automation' => $automation, 'contact' => $contact] = $this->automationWithEmail();
        $this->fakeEmailSends();

        $enrollment = $this->engine()->enroll($automation, $contact);
        $this->engine()->processAllPending();

        // A second worker runs the same step again.
        $step = $this->stepOf($enrollment);
        $step->update(['status' => VisualAutomationContactStep::STATUS_PENDING]);
        $enrollment->refresh()->update(['status' => 'active', 'completed_at' => null]);
        $this->engine()->processStep($step->fresh(), $enrollment->fresh());

        Mail::assertSent(NewsletterMail::class, 1);
        $this->assertSame(1, ContactMail::query()->where('mailable_type', VisualAutomationContactStep::class)->count());
        $this->assertSame('completed', $step->fresh()->status);
    }

    public function test_a_stale_step_is_released_and_sends_one_time(): void
    {
        ['automation' => $automation, 'contact' => $contact, 'tag' => $tag] = $this->automationWithEmail();
        $this->fakeEmailSends();

        $enrollment = $this->engine()->enroll($automation, $contact);

        // A worker claims the step and dies before the mail row exists.
        $this->stepOf($enrollment)->update(['status' => VisualAutomationContactStep::STATUS_PROCESSING]);
        $this->engine()->processAllPending();
        Mail::assertNothingSent();

        $this->travel(VisualAutomationEngine::STALE_PROCESSING_MINUTES + 1)->minutes();
        $this->engine()->processAllPending();
        $this->engine()->processAllPending();

        Mail::assertSent(NewsletterMail::class, 1);
        $this->assertTrue($contact->tags()->whereKey($tag->id)->exists());
    }

    public function test_a_send_that_a_dead_worker_cut_off_is_not_sent_again(): void
    {
        ['automation' => $automation, 'contact' => $contact, 'tag' => $tag] = $this->automationWithEmail();
        $this->fakeEmailSends();

        $enrollment = $this->engine()->enroll($automation, $contact);
        $step = $this->stepOf($enrollment);

        // The earlier worker reserved the row, called SES and died.
        ContactMail::query()->create([
            'contact_id' => $contact->id,
            'mailable_type' => VisualAutomationContactStep::class,
            'mailable_id' => $step->id,
            'status' => 'pending',
            'reserved_at' => now()->subMinutes(30),
        ]);

        $this->engine()->processAllPending();

        Mail::assertNothingSent();
        $mail = $this->mailOf($enrollment);
        $this->assertSame('failed', $mail->status);
        $this->assertSame(VisualAutomationEmailSender::SEND_INTERRUPTED, $mail->failure_reason);
        $this->assertSame('completed', $enrollment->fresh()->status);
        $this->assertFalse($contact->tags()->whereKey($tag->id)->exists());
    }

    public function test_a_suppressed_contact_gets_no_email_and_leaves_the_automation(): void
    {
        ['user' => $user, 'automation' => $automation, 'contact' => $contact, 'tag' => $tag] = $this->automationWithEmail();
        BlacklistedEmail::factory()->for($user)->create(['email' => $contact->email, 'reason' => 'bounce']);
        $this->fakeEmailSends();

        $enrollment = $this->engine()->enroll($automation, $contact);
        $this->engine()->processAllPending();

        Mail::assertNothingSent();
        $this->assertFailedWith($enrollment, VisualAutomationEmailSender::BLACKLISTED);
        $this->assertFalse($contact->tags()->whereKey($tag->id)->exists());
        $this->assertSame('skipped', $this->stepOf($enrollment)->status);
    }

    public function test_an_address_on_the_global_suppression_list_gets_no_email(): void
    {
        ['automation' => $automation, 'contact' => $contact] = $this->automationWithEmail();
        BlacklistedEmail::withoutGlobalScopes()->create(['email' => $contact->email, 'reason' => 'complaint', 'client_id' => null, 'user_id' => null]);
        $this->fakeEmailSends();

        $enrollment = $this->engine()->enroll($automation, $contact);
        $this->engine()->processAllPending();

        Mail::assertNothingSent();
        $this->assertFailedWith($enrollment, VisualAutomationEmailSender::BLACKLISTED);
    }

    public function test_a_sunset_contact_gets_no_email(): void
    {
        ['automation' => $automation, 'contact' => $contact] = $this->automationWithEmail();
        $this->fakeEmailSends();

        $enrollment = $this->engine()->enroll($automation, $contact);
        $contact->forceFill(['sunset_at' => now()])->save();
        $this->engine()->processAllPending();

        Mail::assertNothingSent();
        $this->assertFailedWith($enrollment, VisualAutomationEmailSender::SUNSET);
    }

    public function test_an_unsubscribed_contact_gets_no_email(): void
    {
        ['automation' => $automation, 'contact' => $contact] = $this->automationWithEmail();
        $this->fakeEmailSends();

        $enrollment = $this->engine()->enroll($automation, $contact);
        $contact->forceFill(['unsubscribed_at' => now()])->save();
        $this->engine()->processAllPending();

        Mail::assertNothingSent();
        $this->assertNull($this->mailOf($enrollment));
        $this->assertSame('completed', $enrollment->fresh()->status);
    }

    public function test_the_sender_checks_the_unsubscribe_again(): void
    {
        ['automation' => $automation, 'contact' => $contact] = $this->automationWithEmail();
        $this->fakeEmailSends();

        $enrollment = $this->engine()->enroll($automation, $contact);
        $contact->forceFill(['unsubscribed_at' => now()])->save();

        $outcome = app(VisualAutomationEmailSender::class)->send($this->stepOf($enrollment), $automation, $contact->fresh(), $automation->findNode('email-1'));

        Mail::assertNothingSent();
        $this->assertSame('failed', $outcome->value);
        $this->assertSame(VisualAutomationEmailSender::UNSUBSCRIBED, $this->mailOf($enrollment)->failure_reason);
    }

    public function test_the_sending_gate_stops_the_email(): void
    {
        ['user' => $user, 'automation' => $automation, 'contact' => $contact] = $this->automationWithEmail();
        $user->deactivate();
        $this->fakeEmailSends();

        $enrollment = $this->engine()->enroll($automation, $contact);
        $this->engine()->processAllPending();

        Mail::assertNothingSent();
        $this->assertFailedWith($enrollment, EmailSendingGate::USER_DEACTIVATED_REASON);
    }

    public function test_a_paused_ses_account_stops_the_email(): void
    {
        ['user' => $user, 'automation' => $automation, 'contact' => $contact] = $this->automationWithEmail();
        EmailCredential::factory()->for($user)->create(['quota_fetched_at' => now(), 'sending_enabled' => false]);
        $this->fakeEmailSends();

        $enrollment = $this->engine()->enroll($automation, $contact);
        $this->engine()->processAllPending();

        Mail::assertNothingSent();
        $this->assertFailedWith($enrollment, EmailSendingGate::SES_SENDING_DISABLED_REASON);
    }

    public function test_a_missing_ses_send_permission_stops_the_email(): void
    {
        ['user' => $user, 'automation' => $automation, 'contact' => $contact] = $this->automationWithEmail();
        EmailCredential::factory()->for($user)->create(['permissions_checked_at' => now(), 'can_send_email' => false]);
        $this->fakeEmailSends();

        $enrollment = $this->engine()->enroll($automation, $contact);
        $this->engine()->processAllPending();

        Mail::assertNothingSent();
        $this->assertFailedWith($enrollment, SesPermissionChecker::FAILURE_REASON);
    }

    public function test_ses_throttling_keeps_the_email_and_the_step_sends_it_later(): void
    {
        ['automation' => $automation, 'contact' => $contact, 'tag' => $tag] = $this->automationWithEmail();
        $this->fakeEmailSends(new TransportException('Request to AWS SES API failed.', 0, new AwsException('Throttled', new Command('SendEmail'), ['code' => 'Throttling'])));

        $enrollment = $this->engine()->enroll($automation, $contact);
        $this->engine()->processAllPending();

        $mail = $this->mailOf($enrollment);
        $this->assertSame('pending', $mail->status);
        $this->assertNull($mail->reserved_at);
        $this->assertNull($mail->failure_reason);
        $step = $this->stepOf($enrollment);
        $this->assertSame(VisualAutomationContactStep::STATUS_WAITING, $step->status);
        $this->assertNotNull($step->wait_until);
        $this->assertSame('active', $enrollment->fresh()->status);

        $this->fakeEmailSends();
        $this->travel(VisualAutomationEngine::EMAIL_RETRY_MINUTES + 1)->minutes();
        $this->engine()->processAllPending();

        Mail::assertSent(NewsletterMail::class, 1);
        $this->assertSame('sent', $mail->fresh()->status);
        $this->assertTrue($contact->tags()->whereKey($tag->id)->exists());
        $this->assertSame(1, ContactMail::query()->where('mailable_type', VisualAutomationContactStep::class)->count());
    }

    public function test_a_connection_error_of_the_mailer_is_temporary(): void
    {
        ['automation' => $automation, 'contact' => $contact] = $this->automationWithEmail();
        $this->fakeEmailSends(new TransportException('Connection could not be established.'));

        $enrollment = $this->engine()->enroll($automation, $contact);
        $this->engine()->processAllPending();

        $this->assertSame('pending', $this->mailOf($enrollment)->status);
        $this->assertSame(VisualAutomationContactStep::STATUS_WAITING, $this->stepOf($enrollment)->status);
    }

    public function test_a_rejected_message_fails_with_a_fixed_reason(): void
    {
        ['automation' => $automation, 'contact' => $contact] = $this->automationWithEmail();
        $this->fakeEmailSends(new TransportException('Request to AWS SES API failed.', 0, new AwsException('Email address is not verified: '.$contact->email, new Command('SendEmail'), ['code' => 'MessageRejected'])));

        $enrollment = $this->engine()->enroll($automation, $contact);
        $this->engine()->processAllPending();

        $this->assertFailedWith($enrollment, VisualAutomationEmailSender::MESSAGE_REJECTED);
    }

    public function test_an_unknown_error_fails_with_a_fixed_reason(): void
    {
        ['automation' => $automation, 'contact' => $contact] = $this->automationWithEmail();
        $this->fakeEmailSends(new RuntimeException('Something broke for '.$contact->email));

        $enrollment = $this->engine()->enroll($automation, $contact);
        $this->engine()->processAllPending();

        $this->assertFailedWith($enrollment, VisualAutomationEmailSender::SEND_FAILED);
    }

    public function test_the_send_rate_limit_delays_the_step(): void
    {
        ['user' => $user, 'automation' => $automation, 'contact' => $contact] = $this->automationWithEmail();
        $this->fakeEmailSends();
        RateLimiter::hit('visual-automation-email:'.$user->id, 1);

        $enrollment = $this->engine()->enroll($automation, $contact);
        $this->engine()->processAllPending();

        Mail::assertNothingSent();
        $this->assertSame(VisualAutomationContactStep::STATUS_WAITING, $this->stepOf($enrollment)->status);
        $this->assertSame('pending', $this->mailOf($enrollment)->status);
    }

    public function test_a_node_with_a_deleted_email_is_skipped_and_the_workflow_continues(): void
    {
        ['automation' => $automation, 'email' => $email, 'contact' => $contact, 'tag' => $tag] = $this->automationWithEmail();
        $email->message->delete();
        $email->delete();
        $this->fakeEmailSends();

        $enrollment = $this->engine()->enroll($automation, $contact);
        $this->engine()->processAllPending();

        Mail::assertNothingSent();
        $this->assertNull($this->mailOf($enrollment));
        $this->assertSame('skipped', $this->stepOf($enrollment)->status);
        $this->assertTrue($contact->tags()->whereKey($tag->id)->exists());
    }

    public function test_a_node_does_not_send_the_email_of_another_client(): void
    {
        ['automation' => $automation, 'contact' => $contact] = $this->automationWithEmail();
        $otherUser = User::factory()->create();
        $other = VisualAutomationEmail::factory()
            ->for(VisualAutomation::factory()->for($otherUser))
            ->create(['node_id' => 'email-1']);
        $automation->update(['workflow' => $this->emailWorkflow($other->id)]);
        $this->fakeEmailSends();

        $enrollment = $this->engine()->enroll($automation, $contact);
        $this->engine()->processAllPending();

        Mail::assertNothingSent();
        $this->assertNull($this->mailOf($enrollment));
    }

    public function test_a_node_does_not_send_the_email_of_another_automation_of_the_client(): void
    {
        ['user' => $user, 'automation' => $automation, 'contact' => $contact] = $this->automationWithEmail();
        $other = VisualAutomationEmail::factory()
            ->for(VisualAutomation::factory()->for($user))
            ->create(['node_id' => 'email-1']);
        $automation->update(['workflow' => $this->emailWorkflow($other->id)]);
        $this->fakeEmailSends();

        $enrollment = $this->engine()->enroll($automation, $contact);
        $this->engine()->processAllPending();

        Mail::assertNothingSent();
        $this->assertNull($this->mailOf($enrollment));
    }

    public function test_a_contact_that_enters_again_gets_the_email_again(): void
    {
        ['automation' => $automation, 'contact' => $contact] = $this->automationWithEmail();
        $automation->update(['reentry' => VisualAutomationReentry::AFTER_EXIT]);
        $this->fakeEmailSends();

        $this->engine()->enroll($automation, $contact);
        $this->engine()->processAllPending();

        // The send rate of an account with no SES quota is one email each second.
        $this->travel(2)->seconds();
        $this->engine()->enroll($automation->fresh(), $contact);
        $this->engine()->processAllPending();

        Mail::assertSent(NewsletterMail::class, 2);
        $this->assertSame(2, ContactMail::query()->where('mailable_type', VisualAutomationContactStep::class)->where('status', 'sent')->count());
    }

    public function test_a_named_link_in_the_email_of_a_send_email_step_reaches_ses_as_a_link_tag(): void
    {
        ['automation' => $automation, 'email' => $email, 'contact' => $contact] = $this->automationWithEmail();
        $email->message->update(['html_content' => '<p><a href="https://example.com/sale" data-bm-link="Spring Sale">Buy</a></p>']);
        $this->fakeEmailSends();

        $enrollment = $this->engine()->enroll($automation, $contact);
        $this->engine()->processAllPending();

        $html = (new NewsletterMail($this->mailOf($enrollment)->fresh()))->render();

        $this->assertStringContainsString('ses:tags="bm_link:spring-sale;"', $html);
        $this->assertStringNotContainsString('data-bm-link', $html);
    }

    private function engine(): VisualAutomationEngine
    {
        return app(VisualAutomationEngine::class);
    }

    private function stepOf(VisualAutomationEnrollment $enrollment): VisualAutomationContactStep
    {
        return $enrollment->steps()->where('node_id', 'email-1')->firstOrFail();
    }

    private function mailOf(VisualAutomationEnrollment $enrollment): ?ContactMail
    {
        return ContactMail::query()
            ->where('mailable_type', VisualAutomationContactStep::class)
            ->where('mailable_id', $this->stepOf($enrollment)->id)
            ->first();
    }

    private function assertFailedWith(VisualAutomationEnrollment $enrollment, string $reason): void
    {
        $mail = $this->mailOf($enrollment);

        $this->assertNotNull($mail);
        $this->assertSame('failed', $mail->status);
        $this->assertSame($reason, $mail->failure_reason);
        $this->assertSame('completed', $enrollment->fresh()->status);
        $this->assertNull(Contact::query()->find($enrollment->contact_id)?->tags()->first());
    }
}

<?php

namespace Tests\Feature;

use App\Jobs\ProcessSesEventJob;
use App\Models\Contact;
use App\Models\ContactMail;
use App\Models\VisualAutomation;
use App\Models\VisualAutomationContactStep;
use App\Models\VisualAutomationEnrollment;
use App\Services\VisualAutomationEmailStats;
use App\Services\VisualAutomationEngine;
use App\Support\Tenant;
use App\Support\VisualAutomationReentry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Context;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\Concerns\BuildsSesNotifications;
use Tests\Concerns\BuildsVisualAutomationEmails;
use Tests\TestCase;

/**
 * The SES events and the unsubscribe links of the mails of a send_email
 * node, and the numbers of each node.
 */
class VisualAutomationEmailStatsTest extends TestCase
{
    use BuildsSesNotifications;
    use BuildsVisualAutomationEmails;
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;

    public function test_ses_events_update_the_mail_of_the_node(): void
    {
        ['automation' => $automation, 'contact' => $contact] = $this->automationWithEmail();
        $mail = $this->sentMail($automation, $contact);

        $this->sesEvents($mail, ['Delivery', 'Open', 'Click']);

        $mail->refresh();
        $this->assertNotNull($mail->delivered_at);
        $this->assertNotNull($mail->opened_at);
        $this->assertNotNull($mail->clicked_at);
        $this->assertSame(1, $mail->clicks()->count());
    }

    public function test_a_bounce_and_a_complaint_update_the_mail_of_the_node(): void
    {
        ['automation' => $automation, 'contact' => $contact] = $this->automationWithEmail();
        $mail = $this->sentMail($automation, $contact);

        $this->sesEvents($mail, ['Bounce', 'Complaint']);

        $mail->refresh();
        $this->assertNotNull($mail->bounced_at);
        $this->assertNotNull($mail->complained_at);
        $this->assertNotNull($contact->fresh()->unsubscribed_at);
    }

    public function test_the_unsubscribe_link_of_the_email_unsubscribes_the_contact(): void
    {
        ['automation' => $automation, 'contact' => $contact] = $this->automationWithEmail();
        $mail = $this->sentMail($automation, $contact);
        Context::forgetHidden(Tenant::CONTEXT_KEY);

        $this->get(route('contact-mails.unsubscribe', $mail->uuid))->assertOk();
        $this->post(route('contact-mails.one-click-unsubscribe', $mail->uuid))->assertSuccessful();

        $this->assertNotNull($mail->fresh()->unsubscribed_at);
        $this->assertNotNull(Contact::withoutGlobalScopes()->find($contact->id)->unsubscribed_at);
    }

    public function test_the_numbers_count_each_event_of_each_node(): void
    {
        ['automation' => $automation, 'contact' => $contact, 'user' => $user] = $this->automationWithEmail();
        $first = $this->sentMail($automation, $contact);
        $second = $this->sentMail($automation, Contact::factory()->for($user)->create());
        $this->sesEvents($first, ['Delivery', 'Open', 'Click']);
        $this->sesEvents($second, ['Bounce']);
        $second->forceFill(['unsubscribed_at' => now()])->save();

        $stats = app(VisualAutomationEmailStats::class)->forAutomation($automation);

        $this->assertSame(['email-1'], array_keys($stats));
        $this->assertSame([
            'sent' => 2,
            'delivered' => 1,
            'opened' => 1,
            'clicked' => 1,
            'bounced' => 1,
            'unsubscribed' => 1,
            'failed' => 0,
        ], $stats['email-1']);
    }

    public function test_the_numbers_count_a_contact_that_entered_again_one_time(): void
    {
        ['automation' => $automation, 'contact' => $contact] = $this->automationWithEmail();
        $automation->update(['reentry' => VisualAutomationReentry::AFTER_EXIT]);
        $this->sesEvents($this->sentMail($automation, $contact), ['Open']);
        $this->sesEvents($this->sentMail($automation->fresh(), $contact), ['Open']);

        $this->assertSame(2, ContactMail::query()->where('mailable_type', VisualAutomationContactStep::class)->count());

        $stats = app(VisualAutomationEmailStats::class)->forAutomation($automation);

        $this->assertSame(1, $stats['email-1']['sent']);
        $this->assertSame(1, $stats['email-1']['opened']);
    }

    public function test_the_numbers_count_failed_mails(): void
    {
        ['automation' => $automation, 'contact' => $contact] = $this->automationWithEmail();
        $contact->forceFill(['sunset_at' => now()])->save();
        $this->fakeEmailSends();

        app(VisualAutomationEngine::class)->enroll($automation, $contact);
        app(VisualAutomationEngine::class)->processAllPending();

        $stats = app(VisualAutomationEmailStats::class)->forAutomation($automation);

        $this->assertSame(0, $stats['email-1']['sent']);
        $this->assertSame(1, $stats['email-1']['failed']);
    }

    public function test_the_numbers_do_not_count_the_mails_of_another_automation_or_client(): void
    {
        ['automation' => $automation, 'contact' => $contact] = $this->automationWithEmail();
        $this->sentMail($automation, $contact);

        ['automation' => $otherAutomation, 'contact' => $otherContact] = $this->automationWithEmail();
        $this->sentMail($otherAutomation, $otherContact);
        $this->sentMail($otherAutomation, Contact::factory()->for($otherAutomation->user)->create());

        $this->assertSame(1, app(VisualAutomationEmailStats::class)->forAutomation($automation)['email-1']['sent']);
        $this->assertSame(2, app(VisualAutomationEmailStats::class)->forAutomation($otherAutomation)['email-1']['sent']);
    }

    public function test_a_node_with_no_mail_has_no_numbers(): void
    {
        ['automation' => $automation] = $this->automationWithEmail();

        $this->assertSame([], app(VisualAutomationEmailStats::class)->forAutomation($automation));
    }

    /**
     * Enroll the contact and send the email of the node. The send rate of an
     * account with no SES quota is one email each second, so the clock moves on.
     */
    private function sentMail(VisualAutomation $automation, Contact $contact): ContactMail
    {
        $this->fakeEmailSends();
        $this->actingAsTenant($automation->client_id);

        $enrollment = app(VisualAutomationEngine::class)->enroll($automation, $contact);
        app(VisualAutomationEngine::class)->processAllPending();
        $this->travel(2)->seconds();

        $this->assertInstanceOf(VisualAutomationEnrollment::class, $enrollment);

        return ContactMail::query()
            ->where('mailable_type', VisualAutomationContactStep::class)
            ->where('mailable_id', $enrollment->steps()->where('node_id', 'email-1')->value('id'))
            ->firstOrFail();
    }

    /**
     * @param  list<string>  $types
     */
    private function sesEvents(ContactMail $mail, array $types): void
    {
        $events = array_map(fn (string $type): array => array_filter([
            'eventType' => $type,
            'mail' => ['messageId' => 'ses-'.$mail->uuid, 'tags' => ['contact_mail_uuid' => [$mail->uuid]]],
            'bounce' => $type === 'Bounce' ? ['bounceType' => 'Transient', 'timestamp' => now()->toISOString()] : null,
            'click' => $type === 'Click' ? ['link' => 'https://example.com/a', 'timestamp' => now()->toISOString()] : null,
            'timestamp' => now()->toISOString(),
        ]), $types);

        ProcessSesEventJob::dispatchSync($this->sesNotification($events));
    }
}

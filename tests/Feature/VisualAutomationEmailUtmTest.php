<?php

namespace Tests\Feature;

use App\Actions\SendVisualAutomationEmailTestMail;
use App\Mail\NewsletterMail;
use App\Models\ContactMail;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Models\VisualAutomationContactStep;
use App\Models\VisualAutomationEmail;
use App\Models\VisualAutomationEnrollment;
use App\Services\VisualAutomationEngine;
use App\Support\VisualAutomationUtmParameters;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\Concerns\BuildsVisualAutomationEmails;
use Tests\TestCase;

/**
 * The email of a send_email step gets UTM parameters with the rules of a
 * sequence email, plus utm_content with the node id.
 */
class VisualAutomationEmailUtmTest extends TestCase
{
    use BuildsVisualAutomationEmails;
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;

    private const HTML = '<p>Hi</p>'
        .'<a href="https://example.com/pricing">Pricing</a>'
        .'<a href="https://example.com/sale?utm_campaign=spring">Sale</a>'
        .'<a href="{{ unsubscribe_url }}">Leave</a>';

    private const UTM = 'utm_medium=mail&utm_source=hello-there&utm_campaign=welcome-flow&utm_content=email-1';

    public function test_a_sent_automation_email_has_the_utm_parameters_and_a_clean_unsubscribe_link(): void
    {
        ['automation' => $automation, 'email' => $email, 'contact' => $contact] = $this->automationWithEmail();
        $automation->update(['name' => 'Welcome Flow']);
        $email->message->update(['subject' => 'Hello there', 'html_content' => self::HTML]);
        $this->fakeEmailSends();

        $enrollment = app(VisualAutomationEngine::class)->enroll($automation, $contact);
        app(VisualAutomationEngine::class)->processAllPending();

        $mail = $this->mailOf($enrollment);
        $html = (new NewsletterMail($mail->fresh()))->render();

        $this->assertStringContainsString('href="https://example.com/pricing?'.self::UTM.'"', $html);
        $this->assertStringContainsString('href="https://example.com/sale?utm_medium=mail&utm_source=hello-there&utm_campaign=spring&utm_content=email-1"', $html);
        $this->assertMatchesRegularExpression('#href="[^"]*/unsubscribe/'.$mail->uuid.'[^"?]*"#', $html);
        $this->assertStringNotContainsString('unsubscribe_url', $html);
        $this->assertStringNotContainsString('%7B%7B', $html);
    }

    public function test_the_test_copy_of_an_automation_email_has_the_same_utm_parameters(): void
    {
        ['user' => $user, 'automation' => $automation, 'email' => $email] = $this->automationWithEmail();
        $automation->update(['name' => 'Welcome Flow']);
        $email->message->update(['subject' => 'Hello there', 'html_content' => self::HTML]);
        $this->fakeEmailSends();

        app(SendVisualAutomationEmailTestMail::class)->handle($user, $email->fresh());

        Mail::assertSent(NewsletterMail::class, fn (NewsletterMail $mail): bool => str_contains($mail->render(), 'href="https://example.com/pricing?'.self::UTM.'"'));
    }

    public function test_an_automation_of_another_client_gives_no_parameters(): void
    {
        $email = VisualAutomationEmail::factory()->create(['node_id' => 'email-1']);
        $stranger = User::factory()->create();

        $this->assertSame([], VisualAutomationUtmParameters::for($email, $stranger->client_id, 'Hello'));
        $this->assertSame('email-1', VisualAutomationUtmParameters::for($email, $email->client_id, 'Hello')['utm_content']);
    }

    public function test_an_empty_name_and_subject_get_fixed_values(): void
    {
        $automation = VisualAutomation::factory()->create(['name' => '!!!']);
        $email = VisualAutomationEmail::factory()->for($automation)->create(['client_id' => $automation->client_id, 'node_id' => 'action-1a2b']);

        $this->assertSame([
            'utm_medium' => 'mail',
            'utm_source' => 'automation-email',
            'utm_campaign' => 'automation',
            'utm_content' => 'action-1a2b',
        ], VisualAutomationUtmParameters::for($email, $automation->client_id, null));
    }

    private function mailOf(VisualAutomationEnrollment $enrollment): ContactMail
    {
        $step = $enrollment->steps()->where('node_id', 'email-1')->firstOrFail();

        return ContactMail::query()
            ->where('mailable_type', VisualAutomationContactStep::class)
            ->where('mailable_id', $step->id)
            ->firstOrFail();
    }
}

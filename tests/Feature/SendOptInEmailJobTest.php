<?php

namespace Tests\Feature;

use App\Jobs\SendOptInEmailJob;
use App\Models\Contact;
use App\Models\ContactMail;
use App\Models\EmailIdentity;
use App\Models\MailList;
use App\Models\User;
use App\Services\EmailSendingGate;
use App\Services\UserMailerFactory;
use App\Support\Liquid\LiquidException;
use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Symfony\Component\Mailer\SentMessage;
use Tests\TestCase;

class SendOptInEmailJobTest extends TestCase
{
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config(['mail.use_ses_api' => false]);
        Mail::mailer('array')->getSymfonyTransport()->flush();
        $this->user = User::factory()->create();
    }

    public function test_a_liquid_render_error_ends_as_failed_with_the_fixed_text_and_no_retry(): void
    {
        Exceptions::fake();
        $list = $this->optInList('<p>{{ 10 | divided_by: count }} <a href="{{ opt_in_url }}">Confirm</a></p>');
        $contact = Contact::factory()->for($this->user)->create(['extra_attributes' => ['count' => 0]]);

        $this->runJob($contact, $list);

        $mail = ContactMail::withoutGlobalScopes()->where('mailable_type', MailList::class)->sole();
        $this->assertSame('failed', $mail->status);
        $this->assertSame('Liquid error. Correct the content and send again.', $mail->failure_reason);
        $this->assertNull($mail->sent_at);
        $this->assertCount(0, Mail::mailer('array')->getSymfonyTransport()->messages());
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(LiquidException::class);
    }

    public function test_a_valid_liquid_opt_in_body_sends_rendered(): void
    {
        $list = $this->optInList('<p>{% if vip %}Welcome back{% else %}Welcome{% endif %} {{ name }}. <a href="{{ opt_in_url }}">Confirm</a></p>');
        $contact = Contact::factory()->for($this->user)->create(['name' => 'Ann', 'extra_attributes' => ['vip' => 'yes']]);

        $this->runJob($contact, $list);

        $mail = ContactMail::withoutGlobalScopes()->where('mailable_type', MailList::class)->sole();
        $this->assertSame('sent', $mail->status);
        /** @var SentMessage $sent */
        $sent = Mail::mailer('array')->getSymfonyTransport()->messages()->sole();
        $html = (string) $sent->getOriginalMessage()->getHtmlBody();
        $this->assertStringContainsString('Welcome back Ann.', $html);
        $this->assertStringContainsString('href="'.$mail->opt_in_link.'"', $html);
        $this->assertStringNotContainsString('{%', $html);
    }

    /**
     * Run the job as the queue worker does. A job that the worker must try
     * again calls `release()` or `fail()`, or throws.
     */
    private function runJob(Contact $contact, MailList $list): void
    {
        $queueJob = Mockery::mock(QueueJob::class);
        $queueJob->shouldNotReceive('release');
        $queueJob->shouldNotReceive('fail');

        $job = new SendOptInEmailJob($contact, $list);
        $job->setJob($queueJob);
        $job->handle(app(UserMailerFactory::class), app(EmailSendingGate::class));
    }

    private function optInList(string $html): MailList
    {
        $list = MailList::factory()->for($this->user)->create(['opt_in_enabled' => true]);
        $identity = EmailIdentity::factory()->for($this->user)->create(['configuration_set_name' => 'cs-opt-in']);

        $list->message()->create([
            'user_id' => $this->user->id,
            'client_id' => $this->user->client_id,
            'email_identity_id' => $identity->id,
            'subject' => 'Please confirm',
            'from_email' => $identity->email,
            'html_content' => $html,
            'text_content' => null,
            'markdown_content' => '',
        ]);

        return $list;
    }
}

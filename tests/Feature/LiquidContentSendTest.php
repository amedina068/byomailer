<?php

namespace Tests\Feature;

use App\Jobs\SendNewsletterChunkJob;
use App\Models\Block;
use App\Models\Contact;
use App\Models\ContactMail;
use App\Models\EmailIdentity;
use App\Models\Message;
use App\Models\Newsletter;
use App\Models\User;
use App\Services\NewsletterTransport;
use App\Services\SesBulkEmailService;
use App\Services\SesClientManager;
use App\Services\UserMailerFactory;
use Aws\Command;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use Illuminate\Contracts\Mail\Mailer as MailerContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\PendingMail;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;
use Tests\Concerns\WorksTheSesSendingQueue;
use Tests\TestCase;

class LiquidContentSendTest extends TestCase
{
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;
    use WorksTheSesSendingQueue;

    private User $user;

    private EmailIdentity $identity;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->user->client->forceFill(['postal_address' => '1 Main St, Springfield'])->save();
        $this->identity = EmailIdentity::factory()->for($this->user)->create(['configuration_set_name' => 'cs-liquid']);
        $this->actingAsTenant($this->user->client_id);

        config(['mail.use_ses_api' => false]);
        Mail::mailer('array')->getSymfonyTransport()->flush();
    }

    public function test_a_newsletter_renders_conditions_loops_filters_and_blocks(): void
    {
        Block::factory()->for($this->user)->create(['name' => 'footer', 'html_content' => '<p>{% if vip == "yes" %}Thanks, VIP{% endif %}</p>']);

        $newsletter = $this->newsletter(
            subject: '{{ name | upcase }}, news',
            html: '<p>Hi {{ name }}!</p><ul>{% for item in interests %}<li>{{ item }}</li>{% endfor %}</ul>'
                .'<p>{{ nickname | default: "friend" }} · {{ postal_address }}</p>{{ block.footer }}',
        );
        $contact = $this->contact(['name' => 'Ann <b>', 'extra_attributes' => ['vip' => 'yes', 'interests' => ['email', 'sms']]]);

        $this->runChunk($newsletter, [$contact]);

        $email = $this->sentEmails()->sole();
        $html = (string) $email->getHtmlBody();

        $this->assertSame('ANN <B>, news', $email->getSubject());
        $this->assertStringContainsString('<p>Hi Ann &lt;b&gt;!</p><ul><li>email</li><li>sms</li></ul>', $html);
        $this->assertStringContainsString('<p>friend · 1 Main St, Springfield</p>', $html);
        $this->assertStringContainsString('<p>Thanks, VIP</p>', $html);
    }

    /**
     * The subject prints contact values with no escaping. A value with CR
     * and LF must not add a header or break the Subject line.
     */
    public function test_a_contact_value_with_a_line_break_cannot_add_a_header_through_the_subject(): void
    {
        $newsletter = $this->newsletter(subject: 'News for {{ name }} {{ city }}', html: '<p>{% if name %}Hi{% endif %}</p>');
        $contact = $this->contact([
            'name' => "Ann\r\nBcc: attacker@example.com",
            'extra_attributes' => ['city' => "Paris\nX-Injected: yes\r\n\r\n<p>body</p>"],
        ]);

        $this->runChunk($newsletter, [$contact]);

        $email = $this->sentEmails()->sole();
        $headers = $email->getHeaders();
        $raw = $email->toString();
        [$rawHeaders] = explode("\r\n\r\n", $raw, 2);

        $this->assertStringContainsString('attacker@example.com', (string) $email->getSubject());
        $this->assertCount(1, iterator_to_array($headers->all('subject'), false));
        $this->assertFalse($headers->has('bcc'));
        $this->assertFalse($headers->has('x-injected'));
        $this->assertSame([], $email->getBcc());
        $this->assertSame(1, preg_match_all('/^Subject:/mi', $rawHeaders));
        $this->assertSame(0, preg_match('/^(Bcc|X-Injected):/mi', $rawHeaders));
    }

    public function test_a_liquid_newsletter_sends_one_email_per_contact_through_the_ses_api(): void
    {
        config(['mail.use_ses_api' => true]);

        $clients = Mockery::mock(SesClientManager::class);
        $clients->shouldNotReceive('v2ClientFor');
        $this->app->instance(SesClientManager::class, $clients);
        $this->mailerSends(fn (): PendingMail => new PendingMail(Mail::mailer('array')));

        $newsletter = $this->newsletter(subject: 'Hi', html: '<p>{% if vip %}VIP{% else %}Hello{% endif %} {{ name }}</p>');
        $contacts = [$this->contact(['name' => 'Ann', 'extra_attributes' => ['vip' => 'yes']]), $this->contact(['name' => 'Bob'])];

        $templateName = app(NewsletterTransport::class)->createTemplate($newsletter, $this->user, $newsletter->message);
        $this->runChunk($newsletter, $contacts, $templateName);

        $this->assertNull($templateName);
        [$ann, $bob] = $this->sentEmails()->map(fn (Email $email): string => (string) $email->getHtmlBody())->all();
        $this->assertStringContainsString('<p>VIP Ann</p>', $ann);
        $this->assertStringContainsString('<p>Hello Bob</p>', $bob);
        $this->assertSame(['sent', 'sent'], ContactMail::query()->orderBy('id')->pluck('status')->all());
    }

    /**
     * Plain variant A keeps the SES bulk path. Liquid variant B sends per
     * contact and renders the B message, not the first message of the newsletter.
     */
    public function test_an_ab_send_routes_each_variant_and_renders_its_own_message(): void
    {
        config(['mail.use_ses_api' => true]);
        $this->mailerSends(fn (): PendingMail => new PendingMail(Mail::mailer('array')));

        $newsletter = Newsletter::factory()->for($this->user)->withAbTest()->create(['status' => 'queued']);
        $newsletter->messages()->update(['email_identity_id' => $this->identity->id, 'from_email' => $this->identity->email]);
        $newsletter->messageA->update(['subject' => 'Plain A', 'html_content' => '<p>A {{ name }}</p>', 'text_content' => null]);
        $newsletter->messageB->update(['subject' => 'Liquid B', 'html_content' => '<p>B {% if name %}{{ name }}{% endif %}</p>', 'text_content' => null]);
        [$contactA, $contactB] = [$this->contact(['name' => 'Ann']), $this->contact(['name' => 'Bob'])];

        $ses = Mockery::mock(SesBulkEmailService::class);
        $ses->shouldReceive('createNewsletterTemplate')->once()->with($newsletter, $this->user, $newsletter->messageA)->andReturn('tpl-a');
        $ses->shouldReceive('sendBulkTemplatedEmail')->once()->withArgs(fn (string $template, ...$rest): bool => $template === 'tpl-a')->andReturn([['Status' => 'SUCCESS']]);
        $this->app->instance(SesBulkEmailService::class, $ses);

        $transport = app(NewsletterTransport::class);
        $this->assertSame('tpl-a', $transport->createTemplate($newsletter, $this->user, $newsletter->messageA));
        $this->assertNull($transport->createTemplate($newsletter, $this->user, $newsletter->messageB));
        $this->chunkJob($newsletter, [$contactA], 'tpl-a', $newsletter->messageA)->handle($transport);
        $this->chunkJob($newsletter, [$contactB], null, $newsletter->messageB)->handle($transport);

        $email = $this->sentEmails()->sole();
        $this->assertSame('Liquid B', $email->getSubject());
        $this->assertStringContainsString('<p>B Bob</p>', (string) $email->getHtmlBody());
        $this->assertSame($newsletter->messageB->id, ContactMail::query()->where('contact_id', $contactB->id)->value('message_id'));
    }

    /**
     * The `date` filter throws a real `TypeError` for a list. That contact
     * fails alone with the fixed text. Each other kind of value sends.
     */
    public function test_a_contact_whose_data_breaks_a_filter_fails_alone_and_keeps_its_data_out_of_the_failure(): void
    {
        Exceptions::fake();
        $this->refuseSesSendingSlots(0);

        $newsletter = $this->newsletter(subject: 'Hi', html: '<p>{{ joined | date: "%Y" }} {% if extra %}yes{% endif %} {{ extra }}</p>');
        $broken = $this->contact(['extra_attributes' => ['joined' => ['secret-value-1', 'secret-value-2']]]);
        $sendable = collect([5, true, null, '', ['nested' => ['a']], ['a', 'b']])
            ->map(fn (mixed $value): Contact => $this->contact(['extra_attributes' => ['joined' => '2024-05-01', 'extra' => $value]]));

        dispatch($this->chunkJob($newsletter, [$sendable->first(), $broken, ...$sendable->slice(1)]))->onConnection('database');
        $this->workOneSesSendingJob('newsletter');

        $failed = ContactMail::query()->where('contact_id', $broken->id)->sole();
        $this->assertSame('failed', $failed->status);
        $this->assertSame('Liquid error. Correct the content and send again.', $failed->failure_reason);
        $this->assertSame(6, ContactMail::query()->where('status', 'sent')->count());
        $this->assertCount(6, $this->sentEmails());
        Exceptions::assertReportedCount(1);
        $this->assertDatabaseEmpty('failed_jobs');
        $this->assertDatabaseEmpty('jobs');
    }

    public function test_an_ses_throttle_stops_the_chunk_and_releases_it_with_the_rest_pending(): void
    {
        $sends = 0;
        $mailer = Mockery::mock(MailerContract::class);
        $mailer->shouldReceive('send')->twice()->andReturnUsing(function () use (&$sends): void {
            if (++$sends === 2) {
                throw new TransportException('Request to AWS SES API failed. Reason: Maximum sending rate exceeded.');
            }
        });
        $this->mailerSends(fn (): PendingMail => new PendingMail($mailer));

        $newsletter = $this->newsletter(subject: 'Hi', html: '<p>{% if name %}Hi {{ name }}{% endif %}</p>');
        $contacts = [$this->contact(), $this->contact(), $this->contact()];

        $job = $this->chunkJob($newsletter, $contacts)->withFakeQueueInteractions();
        $job->handle(app(NewsletterTransport::class));

        $job->assertReleased(5);
        $this->assertSame(
            ['sent', 'pending', 'pending'],
            collect($contacts)->map(fn (Contact $contact) => ContactMail::query()->where('contact_id', $contact->id)->value('status'))->all(),
        );
    }

    /**
     * Three failures in a row that are not Liquid failures are an outage.
     * The chunk fails as before Liquid, and the next rows stay pending.
     */
    public function test_three_failures_in_a_row_stop_the_chunk_and_leave_the_next_rows_pending(): void
    {
        $mailer = Mockery::mock(MailerContract::class);
        $mailer->shouldReceive('send')->times(3)->andThrow(new TransportException('Connection to smtp.example.com refused for ann@example.com'));
        $this->mailerSends(fn (): PendingMail => new PendingMail($mailer));

        $newsletter = $this->newsletter(subject: 'Hi', html: '<p>{% if name %}Hi {{ name }}{% endif %}</p>');
        $contacts = [$this->contact(), $this->contact(), $this->contact(), $this->contact(), $this->contact()];

        try {
            $this->runChunk($newsletter, $contacts);
            $this->fail('The third failure in a row must stop the chunk.');
        } catch (TransportException) {
        }

        $rows = collect($contacts)->map(fn (Contact $contact): ContactMail => ContactMail::query()->where('contact_id', $contact->id)->sole());
        $this->assertSame(['failed', 'failed', 'pending', 'pending', 'pending'], $rows->pluck('status')->all());
        $this->assertSame('The email could not be sent (TransportException). See the log.', $rows[0]->failure_reason);
    }

    /**
     * An invalid address, an address that SES refuses and an address that
     * SES calls not valid refuse one mail each. Three in a row are not an
     * outage, so the chunk sends the next mails.
     */
    public function test_three_refused_addresses_in_a_row_fail_only_their_rows_and_the_chunk_continues(): void
    {
        $mailer = $this->sesMailer([
            new AwsException('Address blacklisted.', new Command('SendRawEmail'), ['code' => 'MessageRejected', 'message' => 'Address blacklisted.']),
            new AwsException('Missing final @domain', new Command('SendRawEmail'), ['code' => 'InvalidParameterValue', 'message' => "Missing final '@domain'"]),
            new Result(['MessageId' => 'ses-1']),
            new Result(['MessageId' => 'ses-2']),
        ]);
        $this->mailerSends(fn (): PendingMail => new PendingMail($mailer));

        $newsletter = $this->newsletter(subject: 'Hi', html: '<p>{% if name %}Hi {{ name }}{% endif %}</p>');
        $contacts = [
            $this->contact(['email' => 'not-an-address@@example.com']),
            $this->contact(), $this->contact(), $this->contact(), $this->contact(),
        ];

        $this->runChunk($newsletter, $contacts);

        $rows = collect($contacts)->map(fn (Contact $contact): ContactMail => ContactMail::query()->where('contact_id', $contact->id)->sole());
        $this->assertSame(['failed', 'failed', 'failed', 'sent', 'sent'], $rows->pluck('status')->all());
        $this->assertSame('The email could not be sent (RfcComplianceException). See the log.', $rows[0]->failure_reason);
        $this->assertSame('The email could not be sent (TransportException). See the log.', $rows[1]->failure_reason);
    }

    /**
     * An account or identity error stops each mail, so three in a row stop
     * the chunk and the next rows stay pending.
     */
    #[DataProvider('accountLevelErrors')]
    public function test_three_account_errors_in_a_row_stop_the_chunk(string $code, string $message): void
    {
        $error = fn (): AwsException => new AwsException($message, new Command('SendRawEmail'), ['code' => $code, 'message' => $message]);
        $mailer = $this->sesMailer([$error(), $error(), $error()]);
        $this->mailerSends(fn (): PendingMail => new PendingMail($mailer));

        $newsletter = $this->newsletter(subject: 'Hi', html: '<p>{% if name %}Hi {{ name }}{% endif %}</p>');
        $contacts = [$this->contact(), $this->contact(), $this->contact(), $this->contact()];

        try {
            $this->runChunk($newsletter, $contacts);
            $this->fail('The third account error in a row must stop the chunk.');
        } catch (TransportException) {
        }

        $rows = collect($contacts)->map(fn (Contact $contact): ContactMail => ContactMail::query()->where('contact_id', $contact->id)->sole());
        $this->assertSame(['failed', 'failed', 'pending', 'pending'], $rows->pluck('status')->all());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function accountLevelErrors(): array
    {
        return [
            'sending paused' => ['AccountSendingPausedException', 'Sending is paused for this account.'],
            'mail from not verified' => ['MailFromDomainNotVerifiedException', 'The MAIL FROM domain is not verified.'],
            'identity not verified' => ['MessageRejected', 'Email address is not verified. The following identities failed the check in region US-EAST-1: sender@example.com'],
            'sending suspended' => ['MessageRejected', 'Sending suspended for this account.'],
        ];
    }

    /**
     * Five isolated failures of one class give one report for the chunk.
     */
    public function test_a_failing_exception_class_is_reported_once_for_each_chunk(): void
    {
        Exceptions::fake();
        $sends = 0;
        $mailer = Mockery::mock(MailerContract::class);
        $mailer->shouldReceive('send')->times(9)->andReturnUsing(function () use (&$sends): void {
            if (++$sends % 2 === 1) {
                throw new TransportException('Address rejected');
            }
        });
        $this->mailerSends(fn (): PendingMail => new PendingMail($mailer));

        $newsletter = $this->newsletter(subject: 'Hi', html: '<p>{% if name %}Hi {{ name }}{% endif %}</p>');
        $this->runChunk($newsletter, collect(range(1, 9))->map(fn (): Contact => $this->contact())->all());

        $this->assertSame(5, ContactMail::query()->where('status', 'failed')->count());
        $this->assertSame(4, ContactMail::query()->where('status', 'sent')->count());
        Exceptions::assertReportedCount(1);
    }

    private function newsletter(string $subject, string $html): Newsletter
    {
        $newsletter = Newsletter::factory()->for($this->user)->create(['status' => 'queued']);
        $newsletter->message()->update([
            'email_identity_id' => $this->identity->id,
            'from_email' => $this->identity->email,
            'from_name' => 'Liquid Sender',
            'subject' => $subject,
            'html_content' => $html,
            'text_content' => null,
        ]);

        return $newsletter->fresh();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function contact(array $attributes = []): Contact
    {
        return Contact::factory()->for($this->user)->create($attributes);
    }

    /**
     * @param  list<Contact>  $contacts
     */
    private function chunkJob(Newsletter $newsletter, array $contacts, ?string $templateName = null, ?Message $message = null): SendNewsletterChunkJob
    {
        $message = ($message ?? $newsletter->message)->fresh();

        return new SendNewsletterChunkJob(
            newsletter: $newsletter,
            user: $this->user,
            fromEmail: $message->from_email,
            fromName: $message->from_name,
            contactIds: collect($contacts)->pluck('id')->all(),
            templateName: $templateName,
            message: $message,
            tenantName: null,
        );
    }

    /**
     * @param  list<Contact>  $contacts
     */
    private function runChunk(Newsletter $newsletter, array $contacts, ?string $templateName = null): void
    {
        $this->chunkJob($newsletter, $contacts, $templateName)->handle(app(NewsletterTransport::class));
    }

    private function mailerSends(callable $pendingMail): void
    {
        $factory = Mockery::mock(UserMailerFactory::class);
        $factory->shouldReceive('mailerFor')->andReturnUsing($pendingMail);
        $this->app->instance(UserMailerFactory::class, $factory);
    }

    /**
     * A real SES mailer whose AWS client answers from a queue, so each
     * error reaches the chunk the same way as from SES.
     *
     * @param  list<Result|AwsException>  $responses
     */
    private function sesMailer(array $responses): MailerContract
    {
        return app('mail.manager')->build([
            'transport' => 'ses',
            'key' => 'AKIAEXAMPLEEXAMPLE00',
            'secret' => 'example-secret-key',
            'region' => 'us-east-1',
            'handler' => new MockHandler($responses),
        ]);
    }

    /**
     * @return Collection<int, Email>
     */
    private function sentEmails(): Collection
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages()
            ->map(fn (SentMessage $sent): Email => $sent->getOriginalMessage())
            ->values();
    }
}

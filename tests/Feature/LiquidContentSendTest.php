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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\PendingMail;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class LiquidContentSendTest extends TestCase
{
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;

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
     * @return Collection<int, Email>
     */
    private function sentEmails(): Collection
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages()
            ->map(fn (SentMessage $sent): Email => $sent->getOriginalMessage())
            ->values();
    }
}

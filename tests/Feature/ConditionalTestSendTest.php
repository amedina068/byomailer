<?php

namespace Tests\Feature;

use App\Actions\TestMailSender;
use App\Models\Contact;
use App\Models\EmailIdentity;
use App\Models\Message;
use App\Models\Newsletter;
use App\Models\Sequence;
use App\Models\SequenceStep;
use App\Models\Tag;
use App\Models\User;
use App\Services\UserMailerFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\PendingMail;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Mockery;
use ReflectionClass;
use Symfony\Component\Mailer\SentMessage;
use Tests\TestCase;

/**
 * T-036: a test send of a message with conditional sections tells the author
 * how many sections the test recipient did not see.
 */
class ConditionalTestSendTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private EmailIdentity $identity;

    private Contact $recipient;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->actingAsTenant($this->user->client_id);
        $this->identity = EmailIdentity::factory()->for($this->user)->create(['configuration_set_name' => 'cs-test-send']);
        $this->recipient = Contact::factory()->for($this->user)->create(['email' => $this->user->email]);
        $this->recipient->tags()->attach(Tag::factory()->for($this->user)->create(['name' => 'vip']));
        Tag::factory()->for($this->user)->create(['name' => 'gold']);

        Mail::mailer('array')->getSymfonyTransport()->flush();
        $factory = Mockery::mock(UserMailerFactory::class);
        $factory->shouldReceive('mailerFor')->andReturnUsing(fn (): PendingMail => new PendingMail(Mail::mailer('array')));
        $this->app->instance(UserMailerFactory::class, $factory);
    }

    /**
     * The gold section is hidden. The vip section inside it is hidden too,
     * because its outer section is hidden.
     */
    public function test_a_newsletter_test_send_counts_the_hidden_sections(): void
    {
        $html = self::section('vip', 'VIP code').self::section('gold', 'Gold code'.self::section('vip', 'Gold VIP code'));

        $this->sendNewsletter($html)
            ->assertSessionHas('success', "Test sent to {$this->user->email}. 2 of 3 conditional sections are hidden in this test, because your contact record does not match them.");

        $sent = $this->sentHtml();
        $this->assertStringContainsString('VIP code', $sent);
        $this->assertStringNotContainsString('Gold code', $sent);
        $this->assertStringNotContainsString('Gold VIP code', $sent);
    }

    /**
     * The noun agrees with the number of sections. The verb agrees with the
     * number of hidden sections.
     */
    public function test_the_text_agrees_with_the_counts(): void
    {
        $sent = "Test sent to {$this->user->email}.";

        $this->sendNewsletter('<p>Hi</p>'.self::section('vip', 'VIP code'))
            ->assertSessionHas('success', "{$sent} The conditional section is shown.");

        $this->sendNewsletter(self::section('vip', 'VIP code').self::section('vip', 'More VIP code'))
            ->assertSessionHas('success', "{$sent} All 2 conditional sections are shown.");

        $this->sendNewsletter('<p>Hi</p>'.self::section('gold', 'Gold code'))
            ->assertSessionHas('success', "{$sent} 1 of 1 conditional section is hidden in this test, because your contact record does not match it.");
    }

    public function test_a_message_with_no_section_keeps_the_old_text(): void
    {
        $this->sendNewsletter('<p>Hi</p>')
            ->assertSessionHas('success', 'Test email sent to '.$this->user->email);
    }

    public function test_a_step_test_send_counts_the_hidden_sections(): void
    {
        $step = SequenceStep::factory()->for(Sequence::factory()->for($this->user))->create();
        $this->useContent($step->message, ['html_content' => '<p>Hi</p>'.self::section('gold', 'Gold code').self::section('vip', 'VIP code')]);

        $this->actingAs($this->user)
            ->post(route('sequences.steps.test-mail', ['sequence' => $step->sequence_id, 'sequenceStep' => $step->id]))
            ->assertSessionHas('success', "Test sent to {$this->user->email}. 1 of 2 conditional sections is hidden in this test, because your contact record does not match it.");

        $this->assertStringContainsString('VIP code', $this->sentHtml());
        $this->assertStringNotContainsString('Gold code', $this->sentHtml());
    }

    /**
     * The contact row of the test recipient has only the tag gold, so the
     * vip section is hidden.
     */
    public function test_a_recipient_with_a_tag_that_does_not_match_does_not_get_the_section(): void
    {
        $this->recipient->tags()->sync([Tag::query()->where('name', 'gold')->sole()->id]);

        $this->sendNewsletter('<p>Hi</p>'.self::section('vip', 'VIP code'))
            ->assertSessionHas('success', "Test sent to {$this->user->email}. 1 of 1 conditional section is hidden in this test, because your contact record does not match it.");

        $this->assertStringContainsString('Hi', $this->sentHtml());
        $this->assertStringNotContainsString('VIP code', $this->sentHtml());
    }

    /**
     * With no contact row for the address of the user, the test send uses
     * a new contact with no tags. It sees no section.
     */
    public function test_a_recipient_with_no_contact_row_sees_no_section(): void
    {
        $this->recipient->tags()->detach();
        $this->recipient->forceDelete();

        $this->sendNewsletter('<p>Hi</p>'.self::section('vip', 'VIP code'))
            ->assertSessionHas('success', "Test sent to {$this->user->email}. 1 of 1 conditional section is hidden in this test, because your contact record does not match it.");

        $this->assertStringNotContainsString('VIP code', $this->sentHtml());
    }

    /**
     * The error names the part of the message and keeps the line of the
     * engine. It has no engine text and no contact data.
     */
    public function test_a_liquid_render_error_names_the_part_and_the_line(): void
    {
        Exceptions::fake();
        $this->recipient->update(['extra_attributes' => ['count' => 0]]);
        $section = self::section('vip', 'VIP code');
        $cases = [
            'content' => [['html_content' => "<p>Hi</p>\n<p>Two</p>\n<p>{% include 'x' %}</p>{$section}"], 'Liquid error on line 3.'],
            'subject' => [['subject' => "Hi {% include 'x' %}", 'html_content' => "<p>Hi</p>{$section}"], 'Liquid error on line 1.'],
            // A runtime error of the engine has no line.
            'preview text' => [['preview_text' => 'Hi {{ 10 | divided_by: count }}', 'html_content' => "<p>Hi</p>{$section}"], 'Liquid error.'],
        ];

        foreach ($cases as $part => [$fields, $error]) {
            $this->sendNewsletter($fields)
                ->assertSessionMissing('success')
                ->assertSessionHas('error', "Failed to send test email. The error is in the {$part}. {$error} Correct the content and send again.");
        }

        $this->assertCount(0, Mail::mailer('array')->getSymfonyTransport()->messages());
        // A Liquid error is an error in the content, not in the app.
        Exceptions::assertNothingReported();
    }

    public function test_the_api_returns_a_render_error_in_the_send_field(): void
    {
        $this->recipient->update(['extra_attributes' => ['count' => 0]]);
        $newsletter = Newsletter::factory()->for($this->user)->create();
        $this->useContent($newsletter->message, ['html_content' => '<p>{{ 10 | divided_by: count }}</p>'.self::section('vip', 'VIP code')]);
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson("/api/v1/newsletters/{$newsletter->id}/test-mail")
            ->assertUnprocessable()
            ->assertJsonPath('errors.send', ['Failed to send test email. The error is in the content. Liquid error. Correct the content and send again.'])
            ->assertJsonMissingPath('errors.email_identity_id');
    }

    /**
     * The pages read the flash from the shared Inertia prop, and
     * flashToasts.ts shows it as a toast.
     */
    public function test_the_flash_reaches_the_newsletter_page_and_the_step_page(): void
    {
        $newsletter = Newsletter::factory()->for($this->user)->create();
        $this->useContent($newsletter->message, ['html_content' => '<p>Hi</p>'.self::section('gold', 'Gold code')]);
        $step = SequenceStep::factory()->for(Sequence::factory()->for($this->user))->create();
        $this->useContent($step->message, ['html_content' => "<p>{% include 'x' %}</p>".self::section('vip', 'VIP code')]);
        $stepPage = ['sequence' => $step->sequence_id, 'sequenceStep' => $step->id];

        $this->actingAs($this->user)->from(route('newsletters.preview.show', $newsletter))->followingRedirects()
            ->post(route('newsletters.test-mail', $newsletter))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('newsletters/Create')
                ->where('flash.success', "Test sent to {$this->user->email}. 1 of 1 conditional section is hidden in this test, because your contact record does not match it."));

        $this->actingAs($this->user)->from(route('sequences.steps.show', $stepPage))->followingRedirects()
            ->post(route('sequences.steps.test-mail', $stepPage))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('sequences/steps/Show')
                ->where('flash.error', 'Failed to send test email. The error is in the content. Liquid error on line 1. Correct the content and send again.'));
    }

    /**
     * The count comes from the stored results of the send. The test send
     * does not evaluate the conditions a second time.
     */
    public function test_the_test_mail_sender_does_not_call_the_evaluator(): void
    {
        $source = (string) file_get_contents((string) (new ReflectionClass(TestMailSender::class))->getFileName());

        $this->assertStringNotContainsString('ContentConditionEvaluator', $source);
    }

    /**
     * @param  string|array<string, string>  $content  the HTML, or the message fields to set
     */
    private function sendNewsletter(string|array $content): TestResponse
    {
        $newsletter = Newsletter::factory()->for($this->user)->create();
        $this->useContent($newsletter->message, is_string($content) ? ['html_content' => $content] : $content);

        return $this->actingAs($this->user)->post(route('newsletters.test-mail', $newsletter));
    }

    /**
     * @param  array<string, string>  $fields
     */
    private function useContent(Message $message, array $fields): void
    {
        $message->update([
            'email_identity_id' => $this->identity->id,
            'from_email' => $this->identity->email,
            'text_content' => null,
            ...$fields,
        ]);
    }

    private function sentHtml(): string
    {
        $sent = Mail::mailer('array')->getSymfonyTransport()->messages()->last();
        $this->assertInstanceOf(SentMessage::class, $sent);

        return (string) $sent->getOriginalMessage()->getHtmlBody();
    }

    private static function section(string $tag, string $inner): string
    {
        $condition = [['connector' => 'and', 'category' => 'tags', 'mode' => 'any', 'values' => [$tag]]];

        return '<div data-bm-condition="'.htmlspecialchars((string) json_encode($condition), ENT_QUOTES).'"><p>'.$inner.'</p></div>';
    }
}

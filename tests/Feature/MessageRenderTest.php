<?php

namespace Tests\Feature;

use App\Jobs\SendNewsletterChunkJob;
use App\Mail\NewsletterMail;
use App\Models\Contact;
use App\Models\ContactMail;
use App\Models\EmailIdentity;
use App\Models\Message;
use App\Models\Newsletter;
use App\Models\User;
use App\Services\NewsletterTransport;
use App\Support\Liquid\LiquidException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class MessageRenderTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->actingAsTenant($this->user->client_id);
    }

    public function test_plain_content_renders_with_the_old_replacement(): void
    {
        $message = $this->message(html: '<p>Hi {{ name }}</p>', subject: 'Hi {{name}}');
        $data = ['name' => 'Ann <b>'];

        $this->assertFalse($message->usesLiquid());
        $this->assertSame('<p>Hi Ann &lt;b&gt;</p>', $message->render('<p>Hi {{ name }}</p>', $data));
        $this->assertSame($message->replaceTemplateVariables('Hi {{name}}', $data), $message->render('Hi {{name}}', $data, html: false));
    }

    public function test_content_that_is_not_valid_liquid_renders_with_the_old_replacement(): void
    {
        $message = $this->message(html: '<p>{% if vip %}Hi {{ name }}</p>');

        $this->assertFalse($message->usesLiquid());
        $this->assertSame('<p>{% if vip %}Hi Ann</p>', $message->render('<p>{% if vip %}Hi {{ name }}</p>', ['name' => 'Ann', 'vip' => 'yes']));
    }

    public function test_one_part_that_is_not_valid_liquid_keeps_the_whole_message_on_the_old_replacement(): void
    {
        $message = $this->message(html: '<p>{% if vip %}VIP{% endif %}</p>', subject: 'Save 10{% off %}');

        $this->assertFalse($message->usesLiquid());
    }

    public function test_a_name_that_starts_with_a_digit_keeps_the_old_replacement(): void
    {
        $this->assertFalse($this->message(html: '<p>{{ 1st_url }}</p>')->usesLiquid());
        $this->assertFalse($this->message(html: '<p>{% if vip %}VIP{% endif %} {{ 1st_url }}</p>')->usesLiquid());
        $this->assertFalse($this->message(html: '<p>{% if vip %}VIP{% endif %}</p>', subject: 'Hi {{ 1st_url }}')->usesLiquid());
        $this->assertSame('<p>https://a.test</p>', $this->message(html: '<p>{{ 1st_url }}</p>')->render('<p>{{ 1st_url }}</p>', ['1st_url' => 'https://a.test']));
    }

    public function test_valid_liquid_renders_with_the_engine(): void
    {
        $message = $this->message(html: '<p>{% if vip %}VIP{% else %}Hello{% endif %} {{ name | upcase }}</p>');

        $this->assertTrue($message->usesLiquid());
        $this->assertSame('<p>VIP ANN &lt;B&gt;</p>', $message->render('<p>{% if vip %}VIP{% else %}Hello{% endif %} {{ name | upcase }}</p>', ['vip' => 'yes', 'name' => 'Ann <b>']));
        $this->assertSame('Hello Ann <b>', $message->render('{% if vip %}VIP{% else %}Hello{% endif %} {{ name }}', ['name' => 'Ann <b>'], html: false));
    }

    public function test_the_branch_and_the_fields_are_kept_for_each_message_instance(): void
    {
        $message = $this->message(html: '<p>{% if vip %}{{ name }}{% endif %}</p>');

        $this->assertTrue($message->usesLiquid());
        $this->assertSame(['name', 'vip'], $message->templateFields());

        $message->html_content = '<p>{{ email }}</p>';

        $this->assertTrue($message->usesLiquid());
        $this->assertSame(['name', 'vip'], $message->templateFields());
        $this->assertFalse($message->replicate()->usesLiquid());
    }

    public function test_liquid_template_data_keeps_lists_and_reads_empty_values_as_null(): void
    {
        $message = $this->message(html: '{% for item in interests %}{{ item }}{% endfor %}{{ count }}{{ score }}{% if nickname %}{% endif %}{{ motto }}{{ missing }}{{ name }}');

        $data = $message->templateData($this->contact(), new ContactMail);
        ksort($data);

        $this->assertSame([
            'count' => '3',
            'interests' => ['email', 'café'],
            'missing' => null,
            'motto' => null,
            'name' => 'Ann',
            'nickname' => null,
            'score' => '4.5',
        ], $data);
    }

    public function test_plain_template_data_keeps_the_old_text_values(): void
    {
        $message = $this->message(html: '{{ interests }} {{ count }} {{ nickname }} {{ motto }} {{ name }}');

        $this->assertSame([
            'interests' => json_encode(['email', 'café']),
            'count' => '3',
            'nickname' => '',
            'motto' => '',
            'name' => 'Ann',
        ], $message->templateData($this->contact(), new ContactMail));
    }

    public function test_an_empty_default_leaves_a_liquid_variable_null(): void
    {
        $liquid = $this->message(html: '{% if nickname %}{{ nickname }}{% endif %}{{ city }}');
        $plain = $this->message(html: '{{ nickname }} {{ city }}');
        $defaults = ['nickname' => '', 'city' => 'your city'];

        $this->assertSame(['city' => 'your city', 'nickname' => null], $liquid->resolveTemplateData($this->contact(), new ContactMail, $defaults));
        $this->assertSame(['nickname' => '', 'city' => 'your city'], $plain->resolveTemplateData($this->contact(), new ContactMail, $defaults));
    }

    public function test_the_mailable_renders_liquid_in_the_html_the_text_the_preview_and_the_subject(): void
    {
        $message = $this->message(
            html: '<p>{% if vip %}VIP{% else %}Hello{% endif %} {{ name }}</p><ul>{% for item in interests %}<li>{{ item }}</li>{% endfor %}</ul><p>{{ nickname | default: "friend" }} has {{ count }}</p>',
            subject: '{% if vip %}VIP: {% endif %}News for {{ name | upcase }}',
            preview: '{% if vip %}Early access{% else %}News{% endif %} for {{ name }}',
        );

        $email = $this->send($message, $this->contact(['vip' => 'yes']));
        $html = (string) $email->getHtmlBody();
        $text = (string) $email->getTextBody();

        $this->assertSame('VIP: News for ANN', $email->getSubject());
        $this->assertStringContainsString('<p>VIP Ann</p><ul><li>email</li><li>café</li></ul><p>friend has 3</p>', $html);
        $this->assertStringContainsString('Early access for Ann', $html);
        $this->assertStringContainsString('VIP Ann', $text);
        $this->assertStringContainsString('friend has 3', $text);
        $this->assertStringNotContainsString('{%', $html.$text);
    }

    public function test_a_stored_text_body_renders_in_text_mode(): void
    {
        $message = $this->message(
            html: '<p>{% if vip %}VIP {% endif %}{{ name }}</p>',
            text: '{% if vip %}VIP {% endif %}{{ name }}, you have {{ count }}',
        );

        $email = $this->send($message, $this->contact(['vip' => 'yes']));

        $this->assertSame('VIP Ann, you have 3', trim((string) $email->getTextBody()));
    }

    public function test_a_preview_renders_the_same_output_as_the_send(): void
    {
        $message = $this->message(html: '<p>{% if vip %}VIP{% endif %} {{ name }}</p>');

        $email = $this->send($message, $this->contact(['vip' => 'yes']));

        $this->assertSame((string) $email->getHtmlBody(), (new NewsletterMail(ContactMail::query()->sole()))->render());
    }

    public function test_a_render_error_ends_as_the_fixed_text(): void
    {
        $message = $this->message(html: '<p>{{ 10 | divided_by: count }}</p>');
        $contact = $this->contact(['count' => 0]);
        $contactMail = ContactMail::factory()->create([
            'contact_id' => $contact->id,
            'mailable_id' => $message->messageable_id,
            'message_id' => $message->id,
            'template_data' => $message->resolveTemplateData($contact, new ContactMail),
        ]);

        try {
            (new NewsletterMail($contactMail))->render();
            $this->fail('The render did not fail.');
        } catch (LiquidException $exception) {
            $this->assertSame('Liquid error. Correct the content and send again.', $exception->getMessage());
            $this->assertNotNull($exception->getPrevious());
        }
    }

    public function test_a_removed_tag_in_stored_content_keeps_the_old_replacement(): void
    {
        $message = $this->message(html: '<p>{% if vip %}VIP{% endif %} {% echo name %} {{ name }}</p>');

        $email = $this->send($message, $this->contact(['vip' => 'yes']));

        $this->assertFalse($message->usesLiquid());
        $this->assertStringContainsString('<p>{% if vip %}VIP{% endif %} {% echo name %} Ann</p>', (string) $email->getHtmlBody());
    }

    private function message(string $html, string $subject = 'Hello', ?string $text = null, ?string $preview = null): Message
    {
        $newsletter = Newsletter::factory()->for($this->user)->create();
        $newsletter->message->update([
            'subject' => $subject,
            'preview_text' => $preview,
            'html_content' => $html,
            'text_content' => $text,
        ]);

        return $newsletter->message->fresh();
    }

    /**
     * Contact data is mixed JSON: text, numbers, nulls and lists.
     */
    /**
     * @param  array<string, mixed>  $attributes
     */
    private function contact(array $attributes = []): Contact
    {
        return Contact::factory()->for($this->user)->create([
            'name' => 'Ann',
            'extra_attributes' => [
                'interests' => ['email', 'café'],
                'count' => 3,
                'score' => 4.5,
                'nickname' => null,
                'motto' => '',
                ...$attributes,
            ],
        ]);
    }

    /**
     * Send the newsletter of the message to one contact through the mailer.
     */
    private function send(Message $message, Contact $contact): Email
    {
        config(['mail.use_ses_api' => false]);
        Mail::mailer('array')->getSymfonyTransport()->flush();

        $identity = EmailIdentity::factory()->for($this->user)->create(['configuration_set_name' => 'cs-render']);
        $message->update(['email_identity_id' => $identity->id, 'from_email' => $identity->email]);
        $newsletter = Newsletter::query()->findOrFail($message->messageable_id);
        $newsletter->update(['status' => 'queued']);

        (new SendNewsletterChunkJob(
            newsletter: $newsletter,
            user: $this->user,
            fromEmail: $identity->email,
            fromName: 'Sender',
            contactIds: [$contact->id],
            templateName: null,
            message: $message->fresh(),
            tenantName: null,
        ))->handle(app(NewsletterTransport::class));

        /** @var SentMessage $sent */
        $sent = Mail::mailer('array')->getSymfonyTransport()->messages()->sole();
        /** @var Email $email */
        $email = $sent->getOriginalMessage();

        return $email;
    }
}

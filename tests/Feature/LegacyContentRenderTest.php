<?php

namespace Tests\Feature;

use App\Jobs\SendNewsletterChunkJob;
use App\Models\Block;
use App\Models\Contact;
use App\Models\ContactAttribute;
use App\Models\ContactMail;
use App\Models\EmailIdentity;
use App\Models\EmailTemplate;
use App\Models\Newsletter;
use App\Models\User;
use App\Services\NewsletterTransport;
use App\Services\SesClientManager;
use Aws\Result;
use Aws\SesV2\SesV2Client;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * Content saved before the Liquid engine must send the same email after it.
 *
 * `tests/Fixtures/legacy-content-renders.json` holds the output of the send
 * code from before the Liquid change. The test sends the same content through
 * the mailer path and the SES bulk path. It compares each subject, body and
 * template data map with the fixture. The HTML holds the preview text.
 *
 * The fixture holds the output of version 0.3.0. The cases with the name
 * "Liquid code" have text that is valid Liquid. Version 0.3.0 sent it as
 * text, and a stored email must continue to do that.
 *
 * No later change edits the fixture. To record it again, a
 * developer edits this test on purpose. The test has no record switch.
 */
class LegacyContentRenderTest extends TestCase
{
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;

    private const FIXTURE = __DIR__.'/../Fixtures/legacy-content-renders.json';

    /**
     * @param  array<string, string>  $case
     */
    #[DataProvider('legacyContentProvider')]
    public function test_legacy_content_sends_the_same_email_through_the_mailer(string $name, array $case): void
    {
        $this->assertSame($this->sortMaps($this->fixture('mailer')[$name]), $this->sortMaps($this->sendThroughMailer($case)));
    }

    /**
     * @param  array<string, string>  $case
     */
    #[DataProvider('legacyContentProvider')]
    public function test_legacy_content_sends_the_same_email_through_the_ses_bulk_api(string $name, array $case): void
    {
        $this->assertSame($this->sortMaps($this->fixture('ses')[$name]), $this->sortMaps($this->sendThroughSesBulk($case)));
    }

    /**
     * @return array<string, array{0: string, 1: array<string, string>}>
     */
    public static function legacyContentProvider(): array
    {
        return collect(self::cases())->map(fn (array $case, string $name): array => [$name, $case])->all();
    }

    /**
     * @return array<string, array{subject: string, preview?: string, html: string, text?: string, template?: string}>
     */
    private static function cases(): array
    {
        return [
            'spaced and unspaced placeholders with defaults and missing values' => [
                'subject' => 'News for {{ name }}',
                'preview' => 'Hello {{name}}, read this',
                'html' => '<p>Hi {{ name }} ({{email}}), from {{ company }} in {{ city_label }}.</p><p>Missing: [{{ nickname }}]</p>',
            ],
            'system variables' => [
                'subject' => 'Your update',
                'html' => '<p>{{ postal_address }}</p><p><a href="{{ unsubscribe_url }}">Unsubscribe</a> <a href="{{preferences_url}}">Preferences</a></p>',
            ],
            'query string after a link variable' => [
                'subject' => 'Cart',
                'html' => '<p><a href="{{ checkout_url }}?coupon=X">Buy</a> Are you {{ name }}? Great</p>',
            ],
            'utm on fixed and variable links' => [
                'subject' => 'Links for you',
                'html' => '<p><a href="https://shop.example.com/sale">Sale</a> <a href="{{ checkout_url }}">Cart</a> <a href="https://shop.example.com/?utm_source=keep">Keep</a></p>',
            ],
            'blocks' => [
                'subject' => 'Block {{ block.signature }}',
                'preview' => 'From {{ block.signature }}',
                'html' => '<p>Body</p>{{ block.footer }}',
            ],
            'dotted, hyphen and list attributes' => [
                'subject' => 'Hi {{ first-name }}',
                'html' => '<p>{{ first-name }} lives in {{ address.city }}. Likes {{ interests }}.</p>',
            ],
            'text that is not a placeholder' => [
                'subject' => 'Literal {{ first name }} {% off %}',
                'html' => '<p>{{ first name }} {{#if vip}}VIP{{/if}} {{{ name }}} 100% {% off %} {{ name | upcase }}</p>',
            ],
            'stored text body' => [
                'subject' => 'Text',
                'html' => '<p>Hi {{ name }}</p>',
                'text' => "Hi {{ name }}\nVisit {{ checkout_url }}?coupon=X\n{{ block.signature }}",
            ],
            'email template' => [
                'subject' => 'Templated',
                'html' => '<p>Slot for {{ name }}</p>',
                'template' => '<div class="wrap"><h1>{{ company }}</h1>{{ content }}<footer><a href="{{ unsubscribe_url }}">Leave</a></footer></div>',
            ],
            'full document' => ['subject' => 'Día de {{ name }} – ¡50% off!', 'html' => '<!DOCTYPE html><html><head><style>.a{color:red}@media (max-width:600px){.a{width:100%}}</style></head><body><!--[if mso]><table><tr><td><![endif]--><p class="a">Ñandú &amp; {{ name }} &nbsp; &copy; 😀</p><!--[if mso]></td></tr></table><![endif]--></body></html>'],
            'css braces' => ['subject' => 'Css', 'html' => '<style>.x{a:b}}</style><p style="color:{{ color }}">x {{name}} }} {{ {</p>'],
            'empty' => ['subject' => '', 'html' => ''],
            'unclosed html' => ['subject' => 'Broken', 'html' => '<p>Hi {{ name }<div><a href="https://a.example.com/?q={{ name }}&x=1">go'],
            'named link' => ['subject' => 'Link', 'html' => '<p><a data-bm-link="black-friday" href="https://a.example.com/b">A</a> <a href="mailto:a@b.co">m</a> <a href="#x">h</a></p>'],
            'many placeholders' => ['subject' => '{{name}}{{name}} {{ email }}', 'html' => '<p>{{ name }}{{name}} {{ unsubscribe_link }} {{ id }} {{ 1st_url }} {{ a.b.c }}</p>'],
            'percent text' => ['subject' => '100% {%', 'html' => '<p>50 %} and {% and {{% x %}}</p>'],
            'unicode attribute' => ['subject' => 'Hola', 'html' => '<p>{{ interests }} {{ address }} {{ address.zip }} {{ company }}</p><img src="https://a.example.com/i.png?n={{ name }}" alt="{{ company }}">'],
            'template plain' => ['subject' => 'T', 'html' => '<p>{{ block.footer }}</p>', 'template' => '<html><body>{{content}}<p>{{ postal_address }} {{ preferences_url }}</p></body></html>', 'text' => 'Plain {{ name }} {{ unsubscribe_url }}'],
            'Liquid code: whitespace control' => ['subject' => 'W', 'html' => "<p>\n{{\tname }}\n{{ name}}\n{{-  name -}}</p>"],
            'Liquid code: liquid comment' => ['subject' => 'C', 'html' => '<p>a {% comment %}hidden{% endcomment %} b {{ name }}</p>'],
            'Liquid code: filter upcase' => ['subject' => 'Hi', 'html' => '<p>{{ name | upcase }} end</p>'],
            'Liquid code: if' => ['subject' => 'Hi', 'html' => '<p>{% if name %}YES{% else %}NO{% endif %}</p>'],
            'Liquid code: default' => ['subject' => 'Hi {{ nickname | default: "friend" }}', 'html' => '<p>x</p>'],
            'Liquid code: quoted literal' => ['subject' => 'Hi', 'html' => '<p>{{ "text" }} {{ 5 }}</p>'],
            'Liquid code: a tag alone in a paragraph' => [
                'subject' => 'Sale',
                'html' => '<p style="color:red">{% 50 off %}</p><p>{% if vip %}</p><p>Hello {{ name }}</p><p>{% endif %}</p>',
            ],
            'Liquid code: a tag in a link and a less-than sign' => [
                'subject' => 'Promo',
                'preview' => 'Now {% promo %}',
                'html' => '<p><a href="https://x.example.com/{% promo %}?a=1">Go</a> {% a < b %} end</p>',
            ],
            'Liquid code: a template with tags alone in a paragraph' => [
                'subject' => 'Templated {{ block.promo }}',
                'html' => '<p>Slot {{ block.promo }}</p>',
                'template' => '<table><tr><td><p class="x">{% if vip %}</p>{{ content }}<p>{% endif %}</p></td></tr></table>',
            ],
            'Liquid code: a stored text with a block' => [
                'subject' => 'Text',
                'html' => '<p>{% tag %}</p>{{ block.promo }}',
                'text' => "{% tag %}\n{{ block.promo }}",
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function fixture(string $channel): array
    {
        $fixture = json_decode((string) file_get_contents(self::FIXTURE), true, flags: JSON_THROW_ON_ERROR);

        return $fixture[$channel];
    }

    /**
     * MySQL stores the keys of a JSON object in a different order than
     * SQLite. Sort the keys of the template data maps on both sides, so the
     * test compares only their keys and values.
     *
     * @param  array<string, mixed>  $output
     * @return array<string, mixed>
     */
    private function sortMaps(array $output): array
    {
        foreach (['template_data', 'data'] as $map) {
            if (is_array($output[$map] ?? null)) {
                $output[$map] = self::sortKeys($output[$map]);
            }
        }

        return $output;
    }

    /**
     * Sort the keys of each map recursively. A list keeps its order.
     *
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function sortKeys(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(fn (mixed $item): mixed => is_array($item) ? self::sortKeys($item) : $item, $value);
    }

    /**
     * @param  array<string, mixed>  $case
     * @return array<string, mixed>
     */
    private function sendThroughMailer(array $case): array
    {
        config(['mail.use_ses_api' => false]);
        Mail::mailer('array')->getSymfonyTransport()->flush();

        [$newsletter, $contact] = $this->newsletterFor($case);
        $this->runChunk($newsletter, $contact, null);

        $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);

        /** @var SentMessage $sent */
        $sent = $messages->first();
        /** @var Email $email */
        $email = $sent->getOriginalMessage();

        return $this->normalize([
            'subject' => $email->getSubject(),
            'html' => $email->getHtmlBody(),
            'text' => $email->getTextBody(),
        ], $newsletter);
    }

    /**
     * @param  array<string, mixed>  $case
     * @return array<string, mixed>
     */
    private function sendThroughSesBulk(array $case): array
    {
        config(['mail.use_ses_api' => true]);
        $sesCalls = [];

        $client = Mockery::mock(SesV2Client::class);
        $client->shouldReceive('createEmailTemplate')->andReturnUsing(function (array $args) use (&$sesCalls): Result {
            $sesCalls['template'] = $args['TemplateContent'];

            return new Result([]);
        });
        $client->shouldReceive('sendBulkEmail')->andReturnUsing(function (array $payload) use (&$sesCalls): Result {
            $sesCalls['data'] = json_decode($payload['BulkEmailEntries'][0]['ReplacementEmailContent']['ReplacementTemplate']['ReplacementTemplateData'], true);

            return new Result(['BulkEmailEntryResults' => [['Status' => 'SUCCESS']]]);
        });

        $clients = Mockery::mock(SesClientManager::class);
        $clients->shouldReceive('v2ClientFor')->andReturn($client);
        $this->app->instance(SesClientManager::class, $clients);

        [$newsletter, $contact] = $this->newsletterFor($case);

        $templateName = app(NewsletterTransport::class)->createTemplate($newsletter, $newsletter->user, $newsletter->message);
        $this->runChunk($newsletter, $contact, $templateName);

        return $this->normalize([
            'subject' => $sesCalls['template']['Subject'],
            'html' => $sesCalls['template']['Html'],
            'text' => $sesCalls['template']['Text'],
            'data' => $sesCalls['data'],
        ], $newsletter);
    }

    /**
     * @param  array<string, mixed>  $case
     * @return array{0: Newsletter, 1: Contact}
     */
    private function newsletterFor(array $case): array
    {
        $user = User::factory()->create();
        $user->client->forceFill(['postal_address' => '1 Main St, Springfield'])->save();
        $this->actingAsTenant($user->client_id);

        $identity = EmailIdentity::factory()->for($user)->create(['configuration_set_name' => 'cs-golden']);
        ContactAttribute::factory()->for($user)->create(['name' => 'company', 'default_value' => 'Acme & Sons']);
        Block::factory()->for($user)->create(['name' => 'footer', 'html_content' => '<p>Bye {{ name }}, see <a href="https://example.com/blog">the blog</a></p>']);
        Block::factory()->for($user)->create(['name' => 'promo', 'html_content' => '<p>{% block tag %}</p><p><a href="https://x.example.com/{% b %}">B</a></p>']);
        Block::factory()->for($user)->create(['name' => 'signature', 'html_content' => '<p>The <b>team</b></p>']);

        $template = isset($case['template'])
            ? EmailTemplate::factory()->for($user)->create(['html_content' => $case['template']])
            : null;

        $newsletter = Newsletter::factory()->for($user)->create([
            'status' => 'queued',
            'content_variables' => ['city_label' => 'your city', 'name' => 'Friend'],
        ]);
        $newsletter->message()->update([
            'email_identity_id' => $identity->id,
            'from_email' => $identity->email,
            'from_name' => 'Golden Sender',
            'subject' => $case['subject'],
            'preview_text' => $case['preview'] ?? null,
            'html_content' => $template ? '' : $case['html'],
            'text_content' => $case['text'] ?? null,
            'email_template_id' => $template?->id,
            'template_slot_content' => $template ? $case['html'] : null,
        ]);

        // The content is from before Liquid, so the migration marks it.
        (require database_path('migrations/2027_01_01_000001_add_legacy_placeholders_to_messages_table.php'))->up();

        $contact = Contact::factory()->for($user)->create([
            // The fixture has the id of the contact. MySQL does not start each test at 1.
            'id' => 1,
            'email' => 'ann@example.com',
            'name' => 'Ann <b>&</b> "Q"',
            'extra_attributes' => [
                'first-name' => 'Ann',
                'address' => ['city' => 'Paris'],
                'interests' => ['email', 'café'],
                'checkout_url' => 'https://shop.example.com/cart?a=1&b=2',
                'company' => '',
            ],
        ]);

        return [$newsletter->fresh(), $contact];
    }

    private function runChunk(Newsletter $newsletter, Contact $contact, ?string $templateName): void
    {
        $message = $newsletter->message->fresh();

        (new SendNewsletterChunkJob(
            newsletter: $newsletter,
            user: $newsletter->user,
            fromEmail: $message->from_email,
            fromName: $message->from_name,
            contactIds: [$contact->id],
            templateName: $templateName,
            message: $message,
            tenantName: null,
        ))->handle(app(NewsletterTransport::class));
    }

    /**
     * Add the stored template data, then replace the per-mail values with
     * stable tokens. The rest of the output must match byte for byte.
     *
     * @param  array<string, mixed>  $output
     * @return array<string, mixed>
     */
    private function normalize(array $output, Newsletter $newsletter): array
    {
        $contactMail = ContactMail::query()->where('mailable_id', $newsletter->id)->sole();
        $output['template_data'] = $contactMail->template_data;

        $tokens = [
            $contactMail->unsubscribe_link => '{UNSUBSCRIBE_LINK}',
            $contactMail->preferences_link => '{PREFERENCES_LINK}',
            $contactMail->uuid => '{UUID}',
        ];

        array_walk_recursive($output, function (mixed &$value) use ($tokens): void {
            if (is_string($value)) {
                $value = strtr($value, $tokens);
            }
        });

        return $output;
    }
}

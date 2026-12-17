<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\ContactMail;
use App\Models\Message;
use App\Models\Newsletter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
    private function contact(): Contact
    {
        return Contact::factory()->for($this->user)->create([
            'name' => 'Ann',
            'extra_attributes' => [
                'interests' => ['email', 'café'],
                'count' => 3,
                'score' => 4.5,
                'nickname' => null,
                'motto' => '',
            ],
        ]);
    }
}

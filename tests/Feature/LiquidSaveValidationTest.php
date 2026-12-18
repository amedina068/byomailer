<?php

namespace Tests\Feature;

use App\Rules\ValidLiquid;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * `ValidLiquid` refuses only a value with a `{%` tag that is not valid
 * Liquid. Text from before Liquid saves, and a value that is identical to
 * the stored value always saves.
 */
class LiquidSaveValidationTest extends TestCase
{
    private const HINT = 'Check that each {% if %} and {% for %} has its closing tag.';

    private const UNCLOSED_IF = 'A {% if %} tag has no closing {% endif %} tag.';

    private const RANGE = 'A range must use two whole numbers and hold 1000 numbers or less, for example (1..5).';

    /**
     * @return array<string, array{string, string, ?string}>
     */
    public static function values(): array
    {
        return [
            'a name with a space' => ['html_content', '<p>Hi {{ first name }}</p>', null],
            'handlebars' => ['html_content', '{{#if x}}Hi{{/if}}', null],
            'triple braces' => ['html_content', '{{{ x }}}', null],
            'an unknown filter with no tag' => ['html_content', '{{ x | bad }}', null],
            'a name that starts with a digit' => ['subject', 'Your {{ 1st_url }}', null],
            'valid liquid' => ['html_content', '<p>{% if vip %}VIP{% endif %}</p>', null],
            'raw' => ['html_content', '{% raw %}{{ a }} {% if %}{% endraw %}', null],
            'whitespace control' => ['html_content', '{%- if a -%}x{%- endif -%}', null],
            'an unclosed if in a body' => ['html_content', "<p>Hi</p>\n\n<p>{% if vip %}VIP</p>", 'The email content is not valid Liquid on line 3. '.self::UNCLOSED_IF],
            'an unclosed if in a subject' => ['subject', '{% if vip %}Hi', 'The subject is not valid Liquid. '.self::UNCLOSED_IF],
            'an unclosed if in a preview text' => ['preview_text_b', '{% if vip %}Hi', 'The preview text is not valid Liquid. '.self::UNCLOSED_IF],
            'an unclosed for in an opt-in body' => ['opt_in_html_content', '{% for i in items %}{{ i }}', 'The email content is not valid Liquid on line 1. A {% for %} tag has no closing {% endfor %} tag.'],
            'an unclosed if in an opt-in subject' => ['opt_in_subject', '{% if vip %}Hi', 'The subject is not valid Liquid. '.self::UNCLOSED_IF],
            'an error with no line' => ['html_content', '{% if a %}{{ x | bad }}{% endif %}', 'The email content is not valid Liquid. '.self::HINT],
            'a digit name in a tag' => ['html_content', '{% if a %}{{ 1st_url }}{% endif %}', 'The email content is not valid Liquid on line 1. '.self::HINT],
            'a stray end tag' => ['html_content', 'Hi{% endif %}', 'The email content is not valid Liquid on line 1. A {% endif %} tag has no opening {% if %} tag.'],
            'a stray else' => ['html_content', 'Hi{% else %}', 'The email content is not valid Liquid on line 1. A {% else %} tag must be between {% if %} and {% endif %}.'],
            'a stray when' => ['subject', 'Hi{% when 1 %}', 'The subject is not valid Liquid. A {% when %} tag must be between {% case %} and {% endcase %}.'],
            'an unknown tag' => ['html_content', '50{% off %} today', 'The email content is not valid Liquid on line 1. The {% off %} tag is not available in email content.'],
            'a removed tag' => ['subject', "{% render 'x' %}", 'The subject is not valid Liquid. The {% render %} tag is not available in email content.'],
            'a long range' => ['html_content', '{% for i in (1..5000) %}{{ i }}{% endfor %}', 'The email content is not valid Liquid. '.self::RANGE],
            'a range with a variable' => ['html_content', '{% for i in (1..n) %}{{ i }}{% endfor %}', 'The email content is not valid Liquid. '.self::RANGE],
        ];
    }

    #[DataProvider('values')]
    public function test_the_rule_refuses_only_a_broken_liquid_tag(string $field, string $value, ?string $message): void
    {
        $line = ! str_contains($field, 'subject') && ! str_contains($field, 'preview_text');
        $errors = Validator::make([$field => $value], [$field => [new ValidLiquid(showsLine: $line)]])->errors();

        $this->assertSame($message === null ? [] : [$field => [$message]], $errors->toArray());
    }

    /**
     * @return array<string, array{string, string, string, ?string}>
     */
    public static function storedValues(): array
    {
        $off = 'The email content is not valid Liquid on line 1. The {% off %} tag is not available in email content.';

        return [
            'the editor writes the old tags again' => ['html_content', '<p>Use {% off %} today</p>', '<p style="margin: 0">Use {%&nbsp;off  %} today now </p>', null],
            'an old tag is changed' => ['html_content', '<p>Use {% off %} today</p>', '<p>Use {% of %} today</p>', 'The email content is not valid Liquid on line 1. The {% of %} tag is not available in email content.'],
            'a new tag is added' => ['html_content', '<p>Use {% off %} today</p>', '<p>Use {% off %} today {% if vip %}VIP</p>', $off],
            'the stored value is valid' => ['html_content', '<p>{% if vip %}VIP{% endif %}</p>', '<p>{% if vip %}VIP</p>', 'The email content is not valid Liquid on line 1. '.self::UNCLOSED_IF],
            'a trimmed subject' => ['subject', 'Save 50{% off %} ', 'Save 50{% off %}', null],
            // Accepted (ruling B1): the value stays invalid Liquid, so it sends through the old path.
            'a new unknown filter next to the old tags' => ['html_content', '{% off %} hi', '{% off %} {{ x | nosuchfilter }}', null],
        ];
    }

    #[DataProvider('storedValues')]
    public function test_a_value_with_the_tags_of_an_invalid_stored_value_saves(string $field, string $stored, string $value, ?string $message): void
    {
        $errors = Validator::make([$field => $value], [$field => [new ValidLiquid($stored, showsLine: $field !== 'subject')]])->errors();

        $this->assertSame($message === null ? [] : [$field => [$message]], $errors->toArray());
    }

    public function test_a_value_identical_to_the_stored_value_saves(): void
    {
        $stored = '<p>50{% off %} {% if vip %}VIP</p>';

        $this->assertTrue(Validator::make(['body' => $stored], ['body' => [new ValidLiquid($stored)]])->passes());
        $this->assertSame(
            ['The email content is not valid Liquid on line 1. The {% off %} tag is not available in email content.'],
            Validator::make(['body' => str_replace('vip', 'gold', $stored)], ['body' => [new ValidLiquid($stored)]])->errors()->get('body'),
        );
    }

    /**
     * QA-non-technical-3: the visual editors of the dashboard have no line
     * numbers, so a save from the dashboard (an Inertia request) names the
     * tag and leaves out the line.
     */
    public function test_a_dashboard_save_names_the_tag_and_leaves_out_the_line(): void
    {
        $this->app->instance('request', Request::create('/', 'PATCH', server: ['HTTP_X_INERTIA' => 'true']));
        $value = '<p>Hi</p><p>{% if plan == "pro" %}Pro tip</p>';

        $this->assertSame(
            ['The email content is not valid Liquid. '.self::UNCLOSED_IF],
            Validator::make(['html_content' => $value], ['html_content' => [new ValidLiquid]])->errors()->get('html_content'),
        );
        $this->assertSame(
            ['The email content is not valid Liquid. The {% include %} tag is not available in email content.'],
            Validator::make(['content' => "{% include 'x' %}"], ['content' => [new ValidLiquid]])->errors()->get('content'),
        );
    }
}

<?php

namespace Tests\Unit;

use App\Rules\SafeMarkdown;
use App\Support\EmailElementDefaults;
use App\Support\EmailMarkdown;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Tests\TestCase;

class EmailMarkdownTest extends TestCase
{
    private const P_STYLE = 'font-family: Arial, Helvetica, sans-serif; font-size: 16px; color: #1f2937; font-weight: 400; margin-top: 0; margin-bottom: 16px';

    private const A_STYLE = 'color: #2563eb; text-decoration: underline';

    public function test_it_converts_markdown_to_html_with_the_element_defaults(): void
    {
        $html = EmailMarkdown::toHtml("# Hello\n\nSome **bold** text.");

        $this->assertStringContainsString('<h1 style="font-family: Georgia, &quot;Times New Roman&quot;, serif; font-size: 32px;', $html);
        $this->assertStringContainsString('<p style="'.self::P_STYLE.'">Some <strong>bold</strong> text.</p>', $html);
    }

    public function test_it_gives_the_same_html_as_the_element_defaults_of_the_editor(): void
    {
        $markdown = "## Title\n\nText with a [link](https://example.com).\n\n> A quote";

        $this->assertSame(
            EmailElementDefaults::inline(trim((string) Str::markdown($markdown))),
            EmailMarkdown::toHtml($markdown),
        );
    }

    public function test_links_get_the_link_defaults(): void
    {
        $html = EmailMarkdown::toHtml('[Shop](https://example.com/shop?a=1&b=2)');

        $this->assertStringContainsString('<a href="https://example.com/shop?a=1&amp;b=2" style="'.self::A_STYLE.'">Shop</a>', $html);
    }

    public function test_placeholders_survive_in_link_destinations_images_and_text(): void
    {
        $html = EmailMarkdown::toHtml("Hi {{ first_name }}, **{{ company }}**\n\n[Unsubscribe]({{ unsubscribe_url }}) ![Logo]({{logo_url}}) [Shop](https://example.com/?ref={{ ref }})");

        $this->assertStringContainsString('Hi {{ first_name }}, <strong>{{ company }}</strong>', $html);
        $this->assertStringContainsString('<a href="{{ unsubscribe_url }}" style="'.self::A_STYLE.'">Unsubscribe</a>', $html);
        $this->assertStringContainsString('<img src="{{logo_url}}" alt="Logo">', $html);
        $this->assertStringContainsString('href="https://example.com/?ref={{ ref }}"', $html);
    }

    public function test_dollar_amounts_and_backslashes_survive(): void
    {
        $html = EmailMarkdown::toHtml('Unlimited is $70 for the year, or $37/year. Keep \1 and ${1} and $$ as text.');

        $this->assertStringContainsString('Unlimited is $70 for the year, or $37/year. Keep \1 and ${1} and $$ as text.', $html);
    }

    public function test_utf8_text_stays_utf8(): void
    {
        $html = EmailMarkdown::toHtml('Ñandú, café — “quotes” 🎉');

        $this->assertStringContainsString('Ñandú, café — “quotes” 🎉', $html);
    }

    public function test_nested_lists_get_the_list_defaults(): void
    {
        $html = EmailMarkdown::toHtml("- one\n  - nested\n- two\n\n1. first\n2. second");

        $this->assertSame(2, substr_count($html, '<ul style="'.self::P_STYLE.'">'));
        $this->assertSame(1, substr_count($html, '<ol style="'.self::P_STYLE.'">'));
        $this->assertStringContainsString('<li>nested</li>', $html);
    }

    public function test_raw_html_keeps_its_own_style_properties(): void
    {
        $html = EmailMarkdown::toHtml('<p style="color: #ff0000; font-size: 20px">Red</p>');

        $this->assertStringContainsString('<p style="color: #ff0000; font-size: 20px; font-family: Arial, Helvetica, sans-serif; font-weight: 400; margin-top: 0; margin-bottom: 16px">Red</p>', $html);
    }

    public function test_unsafe_links_lose_their_href(): void
    {
        $html = EmailMarkdown::toHtml('[Click](javascript:alert(1))');

        $this->assertStringNotContainsString('javascript', $html);
        $this->assertStringContainsString('<a style="'.self::A_STYLE.'">Click</a>', $html);
    }

    public function test_blank_markdown_gives_blank_html(): void
    {
        $this->assertSame('', EmailMarkdown::toHtml(''));
        $this->assertSame('', EmailMarkdown::toHtml("  \n "));
    }

    public function test_resolve_replaces_each_markdown_field_with_its_html_field(): void
    {
        $resolved = EmailMarkdown::resolve([
            'subject' => 'Hi',
            'markdown_content' => 'A',
            'markdown_content_b' => 'B',
        ]);

        $this->assertSame([
            'subject' => 'Hi',
            'html_content' => '<p style="'.self::P_STYLE.'">A</p>',
            'html_content_b' => '<p style="'.self::P_STYLE.'">B</p>',
        ], $resolved);
    }

    public function test_resolve_keeps_html_content_when_the_markdown_is_empty(): void
    {
        $this->assertSame(['html_content' => '<p>x</p>'], EmailMarkdown::resolve(['html_content' => '<p>x</p>', 'markdown_content' => null]));
        $this->assertSame(['html_content' => ''], EmailMarkdown::resolve(['markdown_content' => null]));
        $this->assertSame(['subject' => 'x'], EmailMarkdown::resolve(['subject' => 'x']));
    }

    public function test_the_rule_refuses_unsafe_raw_html(): void
    {
        $validator = Validator::make(
            ['markdown_content' => "Hi\n\n<form action=\"https://example.com\"></form>"],
            ['markdown_content' => [new SafeMarkdown]],
        );

        $this->assertSame(
            ['The markdown content contains unsafe HTML. The <form> tag is not allowed.'],
            $validator->errors()->get('markdown_content'),
        );
    }

    public function test_the_rule_refuses_event_handler_attributes_in_raw_html(): void
    {
        $validator = Validator::make(
            ['markdown_content' => '<img src="https://example.com/a.png" onerror="alert(1)">'],
            ['markdown_content' => [new SafeMarkdown]],
        );

        $this->assertSame(['The markdown content contains unsafe HTML content.'], $validator->errors()->get('markdown_content'));
    }

    public function test_script_tags_become_text(): void
    {
        $html = EmailMarkdown::toHtml('<script>alert(1)</script>');

        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }

    public function test_the_rule_refuses_markdown_that_is_too_long_as_html(): void
    {
        $markdown = str_repeat("x\n\n", 30000);
        $this->assertLessThan(SafeMarkdown::MAX_LENGTH, mb_strlen($markdown));

        $validator = Validator::make(['markdown_content' => $markdown], ['markdown_content' => [new SafeMarkdown]]);

        $this->assertSame(
            ['The markdown content is too long after the conversion to HTML. The HTML must not be greater than 524288 characters.'],
            $validator->errors()->get('markdown_content'),
        );
    }
}

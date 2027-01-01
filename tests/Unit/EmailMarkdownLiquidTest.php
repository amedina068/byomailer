<?php

namespace Tests\Unit;

use App\Support\EmailMarkdown;
use App\Support\Liquid;
use Tests\TestCase;

class EmailMarkdownLiquidTest extends TestCase
{
    private const P_STYLE = 'font-family: Arial, Helvetica, sans-serif; font-size: 16px; color: #1f2937; font-weight: 400; margin-top: 0; margin-bottom: 16px';

    public function test_a_tag_in_a_link_destination_stays_intact(): void
    {
        $html = EmailMarkdown::toHtml('[x]({% if a %}http://a{% endif %})');

        $this->assertStringContainsString('href="{% if a %}http://a{% endif %}"', $html);
        $this->assertStringContainsString('href="http://a"', Liquid::render($html, ['a' => true]));
    }

    public function test_a_tag_alone_on_a_line_gets_no_paragraph(): void
    {
        $html = EmailMarkdown::toHtml("{% if a %}\n\nHello\n\n{% endif %}");

        $this->assertSame('{% if a %}<p style="'.self::P_STYLE.'">Hello</p>{% endif %}', str_replace("\n", '', $html));

        foreach ([true, false] as $a) {
            $this->assertDoesNotMatchRegularExpression('/<p[^>]*>\s*<\/p>/', Liquid::render($html, ['a' => $a]));
        }
    }

    public function test_a_loop_leaves_no_empty_paragraph(): void
    {
        $html = EmailMarkdown::toHtml("{% for item in items %}\n\n**{{ item }}**\n\n{% endfor %}");

        $rendered = Liquid::render($html, ['items' => ['one', 'two']]);

        $this->assertDoesNotMatchRegularExpression('/<p[^>]*>\s*<\/p>/', $rendered);
        $this->assertSame(2, substr_count($rendered, '<p style="'.self::P_STYLE.'">'));
    }

    public function test_a_placeholder_alone_on_a_line_keeps_its_paragraph(): void
    {
        $this->assertSame('<p style="'.self::P_STYLE.'">{{ content }}</p>', EmailMarkdown::toHtml('{{ content }}'));
    }

    public function test_tags_survive_in_list_items_code_spans_and_headings(): void
    {
        $html = EmailMarkdown::toHtml("# Hi {{ name | upcase }}\n\n- {% if vip %}VIP{% endif %}\n\nType `{% if a < b %}` to start.");

        $this->assertMatchesRegularExpression('/<h1 [^>]*>Hi \{\{ name \| upcase \}\}<\/h1>/', $html);
        $this->assertStringContainsString('<li>{% if vip %}VIP{% endif %}</li>', $html);
        $this->assertMatchesRegularExpression('/<code[^>]*>\{% if a < b %\}<\/code>/', $html);
    }

    public function test_replacement_syntax_beside_a_tag_stays_as_typed(): void
    {
        $html = EmailMarkdown::toHtml('{% if pro %}$70{% else %}\1 and ${1}{% endif %}');

        $this->assertStringContainsString('{% if pro %}$70{% else %}\1 and ${1}{% endif %}', $html);
    }

    public function test_a_tag_that_spans_lines_stays_whole(): void
    {
        $html = EmailMarkdown::toHtml("Hi {% if\n  a %}there{% endif %}");

        $this->assertStringContainsString("Hi {% if\n  a %}there{% endif %}", $html);
    }
}

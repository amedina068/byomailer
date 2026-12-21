<?php

namespace Tests\Unit;

use App\Support\HtmlToText;
use PHPUnit\Framework\TestCase;

class HtmlToTextTest extends TestCase
{
    public function test_it_keeps_link_urls(): void
    {
        $text = HtmlToText::convert('<p>Read the <a href="https://example.com/post">post</a>.</p>');

        $this->assertStringContainsString('https://example.com/post', $text);
    }

    public function test_it_keeps_paragraph_breaks(): void
    {
        $text = HtmlToText::convert('<p>First</p><p>Second</p>');

        $this->assertStringContainsString('First', $text);
        $this->assertStringContainsString('Second', $text);
        $this->assertStringContainsString("\n", $text);
    }

    public function test_it_returns_an_empty_string_for_empty_input(): void
    {
        $this->assertSame('', HtmlToText::convert(''));
        $this->assertSame('', HtmlToText::convert('   '));
        $this->assertSame('', HtmlToText::convert(null));
    }

    public function test_it_survives_malformed_markup(): void
    {
        $text = HtmlToText::convert('<p>Unclosed <b>bold<p>and another');

        $this->assertStringContainsString('Unclosed', $text);
    }

    public function test_it_leaves_template_placeholders_intact(): void
    {
        $text = HtmlToText::convert('<p>Hello {{ name }}</p>');

        $this->assertStringContainsString('{{ name }}', $text);
    }

    public function test_it_writes_a_link_as_text_and_url(): void
    {
        $this->assertSame(
            'Read the post (https://example.com/post?a=1&b=2).',
            HtmlToText::convert('<p>Read the <a href="https://example.com/post?a=1&amp;b=2"><strong>post</strong></a>.</p>'),
        );
        $this->assertSame('Go ({{ checkout_url }}?coupon=A)', HtmlToText::convert('<p><a href="{{ checkout_url }}?coupon=A">Go</a></p>'));
        $this->assertSame('a@example.com', HtmlToText::convert('<a href="mailto:a@example.com">a@example.com</a>'));
        $this->assertSame('https://example.com', HtmlToText::convert('<a href="https://example.com">https://example.com</a>'));
    }

    public function test_it_writes_a_linked_image_one_time(): void
    {
        $image = '<a href="https://example.com/a"><img src="a.png" alt="Figure"></a>';

        $this->assertSame('Figure (https://example.com/a)', HtmlToText::convert($image));
        $this->assertSame('Swarm (https://example.com/a)', HtmlToText::convert($image.'<p><a href="https://example.com/a">Swarm</a></p>'));
    }

    public function test_it_keeps_list_text_next_to_its_bullet(): void
    {
        $this->assertSame("- One\n- Two\nMore", HtmlToText::convert('<ul><li><p>One</p></li><li><p>Two</p><p>More</p></li></ul>'));
    }

    public function test_it_writes_a_short_rule(): void
    {
        $this->assertSame("A\n\n---\n\nB", HtmlToText::convert('<p>A</p><hr><p>B</p>'));
    }
}

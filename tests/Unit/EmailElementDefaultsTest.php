<?php

namespace Tests\Unit;

use App\Support\EmailElementDefaults;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The PHP port must give the same HTML as inlineElementDefaults() in
 * resources/js/components/tiptap/elementDefaults.ts. The Vitest file
 * elementDefaults.test.ts runs the same cases.
 */
class EmailElementDefaultsTest extends TestCase
{
    private const PARITY_CASES = 'resources/js/components/tiptap/__tests__/elementDefaultsParity.json';

    /**
     * @return array<string, array{string, string}>
     */
    public static function parityCases(): array
    {
        $cases = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/'.self::PARITY_CASES), true, flags: JSON_THROW_ON_ERROR);

        $provided = [];

        foreach ($cases as $case) {
            $provided[$case['name']] = [$case['input'], $case['expected']];
        }

        return $provided;
    }

    #[DataProvider('parityCases')]
    public function test_it_gives_the_same_html_as_the_editor(string $input, string $expected): void
    {
        $this->assertSame($expected, EmailElementDefaults::inline($input));
    }

    public function test_it_reads_the_values_that_the_editor_reads(): void
    {
        $definition = EmailElementDefaults::definition();

        $this->assertSame(['p', 'h1', 'h2', 'h3', 'ul', 'ol', 'blockquote', 'a'], array_keys($definition['elements']));
        $this->assertSame('font-family', $definition['properties']['fontFamily']);
        $this->assertSame(['color' => '#2563eb', 'textDecoration' => 'underline'], $definition['elements']['a']);
    }

    public function test_it_keeps_placeholders_in_href_and_src(): void
    {
        $html = EmailElementDefaults::inline('<p><a href="{{ unsubscribe_url }}">x</a><img src="{{image_url}}" alt=""><a href="https://example.com/?id={{ id }}">y</a></p>');

        $this->assertStringContainsString('href="{{ unsubscribe_url }}"', $html);
        $this->assertStringContainsString('src="{{image_url}}"', $html);
        $this->assertStringContainsString('href="https://example.com/?id={{ id }}"', $html);
    }

    public function test_it_adds_no_document_wrapper(): void
    {
        $html = EmailElementDefaults::inline('<p>x</p>');

        $this->assertStringStartsWith('<p style=', $html);
        $this->assertStringNotContainsString('<html', $html);
        $this->assertStringNotContainsString('<body', $html);
        $this->assertStringNotContainsString('<meta', $html);
    }

    public function test_it_returns_blank_html_unchanged(): void
    {
        $this->assertSame('', EmailElementDefaults::inline(''));
        $this->assertSame("  \n", EmailElementDefaults::inline("  \n"));
    }
}

<?php

namespace Tests\Unit;

use App\Support\EmailHtmlCleaner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class EmailHtmlCleanerTest extends TestCase
{
    private const EDITOR_STYLE = 'font-family: Arial, Helvetica, sans-serif; font-size: 16px; color: #1f2937; font-weight: 400; margin-top: 0; margin-bottom: 16px';

    /**
     * @return array<string, array{string, string}>
     */
    public static function cleanProvider(): array
    {
        $style = self::EDITOR_STYLE;

        return [
            'a paragraph around the slot leaves no empty paragraph' => [
                "<p style=\"{$style}\"><div data-slot=\"content\"><p style=\"{$style}\">Hi</p></div></p><hr>",
                '<p style="margin: 0 0 16px">Hi</p><hr>',
            ],
            'inline slot content keeps the paragraph of the template' => [
                '<p style="text-align: center"><div data-slot="content">Hi <b>you</b></div></p>',
                '<p style="text-align: center">Hi <b>you</b></p>',
            ],
            'a slot with a nested div stays in order' => [
                '<div data-slot="content"><div class="a"><p>One</p></div><p>Two</p></div><p>Footer</p>',
                '<div class="a"><p>One</p></div><p>Two</p><p>Footer</p>',
            ],
            'an equal rgb color is a repeated color' => [
                '<p style="color: rgb(31, 41, 55)">Hi</p>',
                '<p>Hi</p>',
            ],
            'a different value stays' => [
                '<p style="font-size: 14px; color: #6b7280">Hi</p>',
                '<p style="font-size: 14px; color: #6b7280">Hi</p>',
            ],
            'a return to the base value stays' => [
                '<blockquote style="font-family: Georgia, serif"><p style="font-family: Arial, Helvetica, sans-serif">Hi</p></blockquote>',
                '<blockquote style="font-family: Georgia, serif"><p style="font-family: Arial, Helvetica, sans-serif">Hi</p></blockquote>',
            ],
            'a style that the browser sets by itself stays' => [
                '<h2 style="font-size: 16px; font-weight: 400">T</h2><a href="https://e.com" style="color: #1f2937">L</a>',
                '<h2 style="font-size: 16px; font-weight: 400">T</h2><a href="https://e.com" style="color: #1f2937">L</a>',
            ],
            'a table keeps the first style and drops the repeated one' => [
                '<table><tr><td style="font-size: 16px"><p style="font-size: 16px">Hi</p></td></tr></table>',
                '<table><tr><td style="font-size: 16px"><p>Hi</p></td></tr></table>',
            ],
            'a relative size stays' => [
                '<div style="font-size: 1.2em"><p style="font-size: 1.2em">Hi</p></div>',
                '<div style="font-size: 1.2em"><p style="font-size: 1.2em">Hi</p></div>',
            ],
            'a second underline and an empty span go away' => [
                '<a href="https://e.com" style="text-decoration: underline"><span style="font-size: 16px"><u>Go</u></span></a> <u>Keep</u>',
                '<a href="https://e.com" style="text-decoration: underline">Go</a> <u>Keep</u>',
            ],
            'a blockquote keeps its long margins' => [
                '<blockquote style="margin-top: 16px; margin-bottom: 16px">Hi</blockquote>',
                '<blockquote style="margin-top: 16px; margin-bottom: 16px">Hi</blockquote>',
            ],
            'placeholders stay in text, links and styles' => [
                '<p style="color: {{ color }}">{{ name }} <a href="{{ checkout_url }}?coupon=A">Go</a></p>',
                '<p style="color: {{ color }}">{{ name }} <a href="{{ checkout_url }}?coupon=A">Go</a></p>',
            ],
            'a stylesheet stops the style changes' => [
                '<style>p { color: red }</style><p style="color: #1f2937">Hi</p>',
                '<style>p { color: red }</style><p style="color: #1f2937">Hi</p>',
            ],
            'a style that is hard to read stays' => [
                '<p style="color: red; color: #1f2937">A</p><p style="font-size: 16px; font-family: \'Open">B</p>',
                '<p style="color: red; color: #1f2937">A</p><p style="font-size: 16px; font-family: \'Open">B</p>',
            ],
            'a data URL with a semicolon stays' => [
                '<p style="background: url(data:image/png;base64,AA==); font-size: 16px">A</p>',
                '<p style="background: url(data:image/png;base64,AA==)">A</p>',
            ],
            'text without tags stays' => ['Hello & bye', 'Hello & bye'],
            'accents stay' => ['<p>Qro., México · año</p>', '<p>Qro., México · año</p>'],
        ];
    }

    #[DataProvider('cleanProvider')]
    public function test_it_cleans_the_html(string $html, string $expected): void
    {
        $this->assertSame($expected, EmailHtmlCleaner::clean($html));
        $this->assertSame($expected, EmailHtmlCleaner::clean($expected), 'A second run must change nothing.');
    }
}

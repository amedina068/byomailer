<?php

namespace Tests\Unit;

use App\Support\ContentConditions;
use App\Support\Liquid;
use App\Support\Liquid\LiquidException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Compile of conditional sections into Liquid (T-025). The compiled HTML
 * holds no condition JSON and no data-bm-condition attribute.
 */
class ContentConditionsCompileTest extends TestCase
{
    private const NOT_CLOSED = 'A conditional section is not closed. Correct the content and send again.';

    private const NOT_READABLE = 'The email has a conditional section that BYOMailer cannot read. Correct the content and send again.';

    private const TOO_MANY = 'The email has too many conditional sections. Correct the content and send again.';

    private const OVERLAP = 'A conditional section and a Liquid tag overlap. Correct the content and send again.';

    /**
     * @param  list<mixed>  $values
     */
    private static function open(array $values = ['vip'], string $category = 'tags'): string
    {
        $condition = [['connector' => 'and', 'category' => $category, 'mode' => 'any', 'values' => $values]];

        return '<div data-bm-condition="'.htmlspecialchars((string) json_encode($condition), ENT_QUOTES).'">';
    }

    private static function key(string $open): string
    {
        return (string) ContentConditions::parse($open.'</div>')['sections'][0]['key'];
    }

    public function test_a_section_becomes_an_if_on_its_condition_key(): void
    {
        $html = '<p>a</p>'.self::open().'<p>VIP</p></div><p>b</p>';
        $key = self::key(self::open());

        $this->assertMatchesRegularExpression('/^c_[0-9a-f]{64}$/', $key);
        $this->assertSame("<p>a</p>{% if bm_condition.{$key} %}<p>VIP</p>{% endif %}<p>b</p>", ContentConditions::compile($html));
    }

    public function test_html_with_no_section_stays_byte_identical(): void
    {
        $html = '<div><p>{{ name }}</p></div></div><svg></svg>';

        $this->assertSame($html, ContentConditions::compile($html));
    }

    public function test_nested_sections_compile_with_plain_divs_kept(): void
    {
        $inner = self::open(['news'], 'lists');
        $html = self::open().'<div>a</div>'.$inner.'b</div></div>';
        [$outerKey, $innerKey] = [self::key(self::open()), self::key($inner)];

        $this->assertSame(
            "{% if bm_condition.{$outerKey} %}<div>a</div>{% if bm_condition.{$innerKey} %}b{% endif %}{% endif %}",
            ContentConditions::compile($html),
        );
    }

    /**
     * Each hostile value sits inside the JSON of a valid condition and as
     * the raw attribute value of a section.
     *
     * @return array<string, array{string}>
     */
    public static function hostileValues(): array
    {
        $rows = [];

        foreach (["\"x' onmouseover='\"", '{% endif %}{% if true %}', '"}]', '-->'] as $value) {
            $rows["{$value} in the JSON"] = [self::open([$value]).'<p>VIP</p></div><p>after</p>'];
            $rows["{$value} as the double-quoted value"] = ['<div data-bm-condition="'.$value.'"><p>VIP</p></div><p>after</p>'];
            $rows["{$value} as the single-quoted value"] = ["<div data-bm-condition='{$value}'><p>VIP</p></div><p>after</p>"];
        }

        return $rows;
    }

    #[DataProvider('hostileValues')]
    public function test_a_hostile_value_never_reaches_the_output(string $html): void
    {
        try {
            $compiled = ContentConditions::compile($html);
        } catch (LiquidException $exception) {
            // A value that breaks the tag fails the row. It never sends.
            $this->assertContains($exception->getMessage(), [self::NOT_CLOSED, self::NOT_READABLE]);

            return;
        }

        $this->assertStringNotContainsStringIgnoringCase('data-bm-condition', $compiled);
        $this->assertStringNotContainsString('onmouseover', $compiled);
        $this->assertStringNotContainsString('{% if true %}', $compiled);
        $this->assertStringNotContainsString('-->', $compiled);
        $this->assertStringNotContainsString('category', $compiled);
        $this->assertStringEndsWith('<p>after</p>', $compiled);
        $this->assertSame([], ContentConditions::parse($compiled)['sections']);
        $this->assertSame(0, ContentConditions::parse($compiled)['stray']);
        $this->assertSame($compiled, ContentConditions::compile($compiled));
    }

    public function test_a_section_with_an_error_is_hidden_with_its_nested_sections(): void
    {
        $html = '<p>a</p><div data-bm-condition="[{"><p>bad</p>'.self::open().'inner</div></div><p>b</p>';

        $this->assertSame('<p>a</p><p>b</p>', ContentConditions::compile($html));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function failures(): array
    {
        $deep = self::open().self::open(['a']).self::open(['b']).self::open(['c']).'x</div></div></div></div>';
        $many = implode('', array_map(fn (int $i): string => self::open(["t{$i}"]).'x</div>', range(1, 11)));

        return [
            'a section with no close tag' => [self::open().'<p>x</p>', self::NOT_CLOSED],
            'an extra close tag' => [self::open().'x</div></div>', self::NOT_CLOSED],
            'the attribute name in text' => [self::open().'x</div><p>Use data-bm-condition</p>', self::NOT_READABLE],
            'the attribute on a paragraph' => [self::open().'x</div><p data-bm-condition="[]">y</p>', self::NOT_READABLE],
            'the attribute on a close tag' => [self::open().'x</div data-bm-condition="[]">', self::NOT_READABLE],
            // parse() stops at an svg element, and the divs after it do not count.
            'a section in an svg' => ['<svg><title>'.self::open().'x</div></title></svg>', self::NOT_CLOSED],
            'a hand-typed condition read next to a raw section' => ['{% raw %}'.self::open().'SECRET</div>{% endraw %}{% if bm_condition.'.self::key(self::open()).' %}{% endif %}', self::NOT_READABLE],
            'four levels' => [$deep, self::TOO_MANY],
            'eleven conditions' => [$many, self::TOO_MANY],
        ];
    }

    #[DataProvider('failures')]
    public function test_html_that_compile_cannot_read_throws_a_fixed_text(string $html, string $message): void
    {
        $this->expectException(LiquidException::class);
        $this->expectExceptionMessage($message);

        ContentConditions::compile($html);
    }

    /**
     * A section that crosses a Liquid tag, or sits inside raw or comment,
     * would show its text to every contact. Compile refuses it.
     *
     * @return array<string, array{string}>
     */
    public static function overlaps(): array
    {
        $open = self::open();

        return [
            'inside raw' => ['{% raw %}'.$open.'SECRET</div>{% endraw %}'],
            'inside raw with whitespace control' => ['{%- raw -%}'.$open.'SECRET</div>{%- endraw -%}'],
            'inside a comment tag' => ['{% comment %}'.$open.'SECRET</div>{% endcomment %}'],
            'an if that closes inside the section' => ['{% if a %}'.$open.'{% endif %}SECRET</div>'],
            'an if that opens inside the section' => [$open.'{% if a %}SECRET</div>{% endif %}'],
        ];
    }

    #[DataProvider('overlaps')]
    public function test_a_section_that_overlaps_a_liquid_tag_throws(string $html): void
    {
        $this->expectException(LiquidException::class);
        $this->expectExceptionMessage(self::OVERLAP);

        ContentConditions::compile($html);
    }

    /**
     * Compile cannot check output that does not parse as Liquid. Each render
     * of it throws, so it never sends.
     *
     * @return array<string, array{string}>
     */
    public static function unparsableOverlaps(): array
    {
        return [
            'inside a liquid tag' => ["{% liquid assign x = '".self::open()."' %}SECRET</div>"],
            'a raw that opens inside the section' => [self::open().'{% raw %}x</div>{% endraw %}SECRET'],
        ];
    }

    #[DataProvider('unparsableOverlaps')]
    public function test_a_section_that_breaks_the_liquid_never_renders(string $html): void
    {
        $compiled = ContentConditions::compile($html);

        $this->expectException(LiquidException::class);

        Liquid::render($compiled, []);
    }

    public function test_a_section_around_a_whole_if_still_works(): void
    {
        $key = self::key(self::open());
        $compiled = ContentConditions::compile(self::open().'{% if plan == "pro" %}Pro{% endif %} VIP</div>');

        $this->assertSame('Pro VIP', Liquid::render($compiled, ['plan' => 'pro', 'bm_condition' => [$key => true]]));
        $this->assertSame('', Liquid::render($compiled, ['plan' => 'pro']));
    }

    public function test_ten_conditions_and_three_levels_compile(): void
    {
        $ten = implode('', array_map(fn (int $i): string => self::open(["t{$i}"]).'x</div>', range(1, 10)));
        $three = self::open().self::open(['a']).self::open(['b']).'x</div></div></div>';

        $this->assertSame(10, substr_count(ContentConditions::compile($ten), '{% endif %}'));
        $this->assertSame(3, substr_count(ContentConditions::compile($three), '{% endif %}'));
    }

    public function test_a_contact_field_that_only_starts_with_the_condition_name_compiles(): void
    {
        $compiled = ContentConditions::compile(self::open().'{{ bm_conditionfoo }}</div>');

        $this->assertStringEndsWith('{{ bm_conditionfoo }}{% endif %}', $compiled);
    }

    public function test_compile_is_idempotent(): void
    {
        $html = '<p>{% if vip %}hi{% endif %}</p>'.self::open().'<div>x</div></div>';
        $compiled = ContentConditions::compile($html);

        $this->assertSame($compiled, ContentConditions::compile($compiled));
    }

    public function test_a_hand_written_if_and_a_section_render_together(): void
    {
        $html = '<p>{% if plan == "pro" %}Pro{% endif %}</p>'.self::open().'<p>VIP</p></div>';
        $compiled = ContentConditions::compile($html);
        $key = self::key(self::open());

        $this->assertSame('<p>Pro</p><p>VIP</p>', Liquid::render($compiled, ['plan' => 'pro', 'bm_condition' => [$key => true]]));
        $this->assertSame('<p>Pro</p>', Liquid::render($compiled, ['plan' => 'pro']));
        $this->assertSame('<p></p>', Liquid::render($compiled, ['plan' => 'free', 'bm_condition' => [$key => false]]));
    }
}

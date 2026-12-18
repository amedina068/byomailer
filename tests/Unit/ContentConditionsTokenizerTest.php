<?php

namespace Tests\Unit;

use App\Enums\FilterCategory;
use App\Models\User;
use App\Support\ContentConditions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The tokenizer table of the security review (T-023) and the shape check
 * and key of a condition (T-024). Each row of the table is a required test.
 */
class ContentConditionsTokenizerTest extends TestCase
{
    use RefreshDatabase;

    private const VIP = [['connector' => 'and', 'category' => 'tags', 'mode' => 'any', 'values' => ['vip']]];

    /** A ">" in the value proves that a quoted ">" does not end the tag. */
    private const GREATER_THAN = [['category' => 'tags', 'mode' => 'any', 'values' => ['a>b']]];

    /**
     * @param  array<array-key, mixed>|string  $condition
     */
    private static function attribute(array|string $condition = self::VIP): string
    {
        return htmlspecialchars(is_string($condition) ? $condition : (string) json_encode($condition), ENT_QUOTES);
    }

    /**
     * @param  array<array-key, mixed>|string  $condition
     */
    private static function open(array|string $condition = self::VIP): string
    {
        return '<div data-bm-condition="'.self::attribute($condition).'">';
    }

    /**
     * @return array<string, mixed>
     */
    private function onlySection(string $html): array
    {
        $result = ContentConditions::parse($html);

        $this->assertCount(1, $result['sections']);

        return $result['sections'][0];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function readableSections(): array
    {
        $value = self::attribute(self::GREATER_THAN);

        return [
            'double-quoted value with ">"' => ['<div data-bm-condition="'.$value.'">x</div>'],
            'single-quoted value with ">"' => ['<div data-bm-condition=\''.json_encode(self::GREATER_THAN).'\'>x</div>'],
            'comment is one token' => ['<div data-bm-condition="'.$value.'">x<!-- </div> -->b</div>'],
            'script and style text is skipped' => ['<div data-bm-condition="'.$value.'">x<script>var a = "</div><div>";</script><STYLE>/* <div> */ div { color: red }</style ><p>y</p></div>'],
            'div in a quoted attribute of another tag' => ['<div data-bm-condition="'.$value.'">x<a title="<div>" data-x=\'</div>\'>y</a></div>'],
            'attribute name without case' => ['<div DATA-BM-CONDITION="'.$value.'">x</div>'],
            'whitespace around the equals sign' => ["<div data-bm-condition \t=\n \"".$value.'">x</div>'],
            'upper-case tags and a space in the close tag' => ['<DIV data-bm-condition="'.$value.'">x</DIV >'],
            'self-closing div opens a div as in a browser' => ['<div data-bm-condition="'.$value.'"/>x</div>'],
        ];
    }

    #[DataProvider('readableSections')]
    public function test_the_parser_reads_the_tag_and_the_close_tag_of_a_section(string $html): void
    {
        $section = $this->onlySection($html);

        $this->assertTrue(ContentConditions::parse($html)['balanced']);
        $this->assertNull($section['error']);
        $this->assertSame(self::GREATER_THAN, $section['condition']);
        $this->assertSame(strpos($html, '>x') + 1, $section['open_end']);
        $this->assertSame(strripos($html, '</div'), $section['close_start']);
        $this->assertSame(strlen($html), $section['close_end']);
    }

    public function test_a_section_reports_its_offsets_value_and_condition(): void
    {
        $html = '<p>a</p>'.self::open().'<p>VIP</p></div><p>b</p>';

        $result = ContentConditions::parse($html);
        $section = $result['sections'][0];

        $this->assertTrue($result['balanced']);
        $this->assertSame(1, $section['number']);
        $this->assertSame(1, $section['depth']);
        $this->assertSame(self::open(), substr($html, $section['open_start'], $section['open_end'] - $section['open_start']));
        $this->assertSame('</div>', substr($html, $section['close_start'], $section['close_end'] - $section['close_start']));
        $this->assertSame(self::attribute(), $section['raw']);
        $this->assertSame(self::VIP, $section['condition']);
        $this->assertNull($section['error']);
    }

    /**
     * The close-tag offset of each section. null means that the section has no close tag.
     *
     * @return array<string, array{string, bool, list<int|null>}>
     */
    public static function balanceFlags(): array
    {
        return [
            'no section' => ['<div><p>Hello {{ name }}</p></div>', true, []],
            'plain div inside a comment' => ['<!-- <div> --><p>x</p>', true, []],
            'section inside a comment' => ['<!-- '.self::open().' <div> --><p>x</p>', false, []],
            'attribute name in plain text' => ['<p>Use DATA-BM-CONDITION for a section.</p>', false, []],
            'self-closing plain div with a close tag' => ['<div/><p>x</p></div>', true, []],
            'self-closing plain div with no close tag' => ['<div/><p>x</p>', false, []],
            'early close tag' => ['</div><div>x</div>', false, []],
            'extra close tag' => ['<div>x</div></div>', false, []],
            'section with no close tag' => [self::open().'x', false, [null]],
            'section in an svg title' => ['<svg><title>'.self::open().'SECRET</div></title></svg>', false, []],
            'section in an svg style' => ['<svg><style>'.self::open().'SECRET</div></style></svg>', false, []],
            'upper-case math element' => ['<p>x</p><MATH><mi>x</mi></MATH>', false, []],
            'tag cut off by the end of the html' => ['<p>x</p><div data-bm-condition="[{&quot;category&quot;', false, []],
        ];
    }

    /**
     * @param  list<int|null>  $closeStarts
     */
    #[DataProvider('balanceFlags')]
    public function test_the_balance_flag(string $html, bool $balanced, array $closeStarts): void
    {
        $result = ContentConditions::parse($html);

        $this->assertSame($balanced, $result['balanced']);
        $this->assertSame($closeStarts, array_column($result['sections'], 'close_start'));
    }

    public function test_nested_sections_are_numbered_in_order_and_the_result_counts_conditions_and_depth(): void
    {
        $segment = self::open(['segment_id' => 4]);
        $html = self::open().'<div>'.$segment.self::open().'a</div></div></div></div>'.$segment.'b</div>';

        $result = ContentConditions::parse($html);

        $this->assertTrue($result['balanced']);
        $this->assertSame([1, 2, 3, 4], array_column($result['sections'], 'number'));
        $this->assertSame([1, 2, 3, 1], array_column($result['sections'], 'depth'));
        $this->assertSame(strpos($html, '</div>'), $result['sections'][2]['close_start']);
        $this->assertSame(2, $result['conditions']);
        $this->assertSame(3, $result['depth']);
        $this->assertSame(0, ContentConditions::parse('<p>x</p>')['depth']);
        $this->assertSame(0, ContentConditions::parse(self::open('[]').'x</div>')['conditions']);
    }

    /**
     * The test compares the CPU time of two input sizes in the same process,
     * so a slow or busy machine cannot fail it. Four times the sections takes about four
     * times as long when the parser is linear, and about sixteen times as
     * long when it is quadratic. A fixed time limit failed under the CPU load
     * of a parallel run (QA B-048).
     */
    public function test_parse_time_grows_linearly_with_the_number_of_nested_sections(): void
    {
        $small = str_repeat('<div data-bm-condition>', 5425);
        $large = str_repeat('<div data-bm-condition>', 21700);

        ContentConditions::parse($small);
        $smallSeconds = INF;
        $largeSeconds = INF;

        // Alternate the two sizes and keep the best time of each, so a short spike does not decide the result.
        for ($round = 0; $round < 5; $round++) {
            $smallSeconds = min($smallSeconds, self::secondsToParse($small));
            $largeSeconds = min($largeSeconds, self::secondsToParse($large));
        }

        $this->assertLessThan(8.0, $largeSeconds / $smallSeconds, sprintf('5425 sections: %.3fs, 21700 sections: %.3fs', $smallSeconds, $largeSeconds));

        $result = ContentConditions::parse($large);
        $this->assertCount(21700, $result['sections']);
        $this->assertSame(21700, $result['sections'][21699]['depth']);
    }

    /**
     * The CPU time of this process, not the wall time. When other processes
     * use the CPU, the wall time of the larger input grew up to ten times.
     */
    private static function secondsToParse(string $html): float
    {
        $before = getrusage();
        ContentConditions::parse($html);
        $after = getrusage();

        return self::cpuSeconds($after) - self::cpuSeconds($before);
    }

    /**
     * @param  array<string, int>  $usage
     */
    private static function cpuSeconds(array $usage): float
    {
        return $usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec'] + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1e6;
    }

    public function test_html_over_the_length_cap_is_unbalanced(): void
    {
        $this->assertTrue(ContentConditions::parse(str_repeat('x', ContentConditions::MAX_HTML_BYTES))['balanced']);

        $result = ContentConditions::parse(str_repeat('x', ContentConditions::MAX_HTML_BYTES + 1));

        $this->assertFalse($result['balanced']);
        $this->assertSame([], $result['sections']);
    }

    public function test_a_condition_attribute_on_a_tag_that_is_not_a_div_is_counted_as_stray(): void
    {
        $result = ContentConditions::parse('<div><p data-bm-condition="'.self::attribute().'">x</p></div data-bm-condition="[]">');

        $this->assertSame([], $result['sections']);
        $this->assertSame(2, $result['stray']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function tokenErrors(): array
    {
        $json = 'Section 1: the condition is not valid JSON.';

        return [
            'unquoted value' => ['<div data-bm-condition=[{"category":"tags"}]>x</div>', 'Section 1: put the data-bm-condition value in quotes.'],
            'two attributes on one div' => ['<div data-bm-condition="'.self::attribute().'" Data-Bm-Condition="[]">x</div>', 'Section 1: a section can have only one data-bm-condition attribute.'],
            'value "x\' onmouseover=\'"' => ['<div data-bm-condition="x\' onmouseover=\'">x</div>', $json],
            'value "}]' => ['<div data-bm-condition=\'"}]\'>x</div>', $json],
            'value -->' => ['<div data-bm-condition="-->">x</div>', $json],
            'no value' => ['<div data-bm-condition>x</div>', $json],
        ];
    }

    #[DataProvider('tokenErrors')]
    public function test_a_doubtful_value_is_an_error_and_never_a_condition(string $html, string $error): void
    {
        $section = $this->onlySection($html);

        $this->assertTrue(ContentConditions::parse($html)['balanced']);
        $this->assertSame($error, $section['error']);
        $this->assertNull($section['condition']);
        $this->assertNull($section['key']);
    }

    public function test_filter_category_gets_no_segment_case_and_the_newsletter_filters_path_still_refuses_it(): void
    {
        $this->assertNull(FilterCategory::tryFrom('segment'));

        Sanctum::actingAs(User::factory()->create(), ['*']);

        $this->postJson('/api/v1/newsletters', [
            'title' => 'Segment filter',
            'status' => 'draft',
            'filters' => [['category' => 'segment', 'mode' => 'any', 'values' => [1]]],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['filters.0.category' => 'The selected filters.0.category is invalid.']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function attributeFilter(string $value): array
    {
        return [['connector' => 'and', 'category' => 'attributes', 'mode' => 'all', 'values' => [['key' => 'plan', 'operator' => 'equals', 'value' => $value]]]];
    }

    /**
     * A string condition is raw JSON. An array condition is encoded.
     *
     * @return array<string, array{array<array-key, mixed>|string, string|null}>
     */
    public static function shapes(): array
    {
        $liquid = 'Section 1: a condition cannot contain {{ or {%.';
        $segmentId = 'Section 1: segment_id must be a positive whole number.';
        $segmentObject = 'Section 1: use {"segment_id": n} for a segment.';
        $empty = 'Section 1: the condition has no filters.';
        $noCategory = 'Section 1: the category "" cannot be used in a condition.';

        return [
            '10 filters' => [array_fill(0, 10, self::VIP[0]), null],
            '11 filters' => [array_fill(0, 11, self::VIP[0]), 'Section 1: a condition can have at most 10 filters.'],
            '4096 one-byte characters' => [self::attributeFilter(str_repeat('a', 4096)), null],
            '2049 two-byte characters (4098 bytes)' => [self::attributeFilter(str_repeat('é', 2049)), 'Section 1: a filter value can have at most 4096 bytes.'],
            '{{ in a value' => [self::attributeFilter('{{ first_name }}'), $liquid],
            '{% in a value' => [self::attributeFilter('{% if true %}'), $liquid],
            'JSON-escaped {{ in a value' => ['[{"category":"tags","mode":"any","values":["'.str_repeat(chr(92).'u007b', 2).' x }}"]}]', $liquid],
            'Liquid that is not JSON' => ['{% endif %}{% if true %}', $liquid],
            'segment_id 4' => [['segment_id' => 4], null],
            'segment_id 0' => ['{"segment_id":0}', $segmentId],
            'segment_id -1' => ['{"segment_id":-1}', $segmentId],
            'segment_id "4"' => ['{"segment_id":"4"}', $segmentId],
            'segment_id 4.5' => ['{"segment_id":4.5}', $segmentId],
            'segment_id null' => ['{"segment_id":null}', $segmentId],
            'segment category in a list' => [[['category' => 'segment', 'mode' => 'any', 'values' => [4]]], $segmentObject],
            'segment object with another key' => [['segment_id' => 4, 'category' => 'tags'], $segmentObject],
            'empty list' => ['[]', $empty],
            'empty object' => ['{}', $empty],
            'JSON string' => ['"vip"', $empty],
            'JSON number' => ['4', $empty],
            'category attributes' => [[['category' => 'attributes', 'mode' => 'any', 'values' => [1]]], null],
            'category tags' => [[['category' => 'tags', 'mode' => 'any', 'values' => [1]]], null],
            'category lists' => [[['category' => 'lists', 'mode' => 'any', 'values' => [1]]], null],
            'category topics' => [[['category' => 'topics', 'mode' => 'any', 'values' => [1]]], null],
            'category date' => [[['category' => 'date', 'operator' => 'opened', 'values' => ['x']]], 'Section 1: the category "date" cannot be used in a condition.'],
            'category engagement' => [[['category' => 'engagement', 'operator' => 'opened', 'values' => ['x']]], 'Section 1: the category "engagement" cannot be used in a condition.'],
            'category location' => [[['category' => 'location', 'operator' => 'opened', 'values' => ['x']]], 'Section 1: the category "location" cannot be used in a condition.'],
            'no category' => [[['mode' => 'any', 'values' => ['vip']]], $noCategory],
            'filter that is not an object' => [['vip'], $noCategory],
        ];
    }

    /**
     * @param  array<array-key, mixed>|string  $condition
     */
    #[DataProvider('shapes')]
    public function test_the_shape_check(array|string $condition, ?string $error): void
    {
        $section = $this->onlySection(self::open($condition).'x</div>');

        $this->assertSame($error, $section['error']);

        if ($error !== null) {
            $this->assertNull($section['condition']);
            $this->assertNull($section['key']);
        }
    }

    /**
     * @param  array<array-key, mixed>|string  $condition
     */
    private function keyOf(array|string $condition): ?string
    {
        return $this->onlySection(self::open($condition).'x</div>')['key'];
    }

    public function test_the_key_ignores_key_order_changes_with_one_character_and_is_stable_for_unicode(): void
    {
        $key = $this->keyOf(self::VIP);

        $this->assertMatchesRegularExpression('/^c_[0-9a-f]{64}$/', (string) $key);
        $this->assertSame($key, $this->keyOf([['values' => ['vip'], 'mode' => 'any', 'category' => 'tags', 'connector' => 'and']]));
        $this->assertNotSame($key, $this->keyOf([['connector' => 'and', 'category' => 'tags', 'mode' => 'any', 'values' => ['vit']]]));

        // Unicode gives the same key on each run, written as is or as JSON escapes.
        $canonical = '[{"category":"attributes","mode":"all","values":[{"key":"ciudad","value":"東京"}]},{"category":"tags","mode":"any","values":["café"]}]';
        $expected = 'c_'.hash('sha256', $canonical);

        $this->assertSame($expected, $this->keyOf($canonical));

        $escaped = '[{"values":[{"value":'.json_encode('東京').',"key":"ciudad"}],"mode":"all","category":"attributes"},{"mode":"any","values":['.json_encode('café').'],"category":"tags"}]';

        $this->assertStringContainsString(chr(92).'u6771', $escaped);
        $this->assertSame($expected, $this->keyOf($escaped));
    }
}

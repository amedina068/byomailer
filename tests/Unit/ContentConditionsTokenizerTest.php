<?php

namespace Tests\Unit;

use App\Support\ContentConditions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The tokenizer table of the security review. Each row is a required test.
 */
class ContentConditionsTokenizerTest extends TestCase
{
    use RefreshDatabase;

    private const VIP = [['connector' => 'and', 'category' => 'tags', 'mode' => 'any', 'values' => ['vip']]];

    /**
     * @param  array<array-key, mixed>  $condition
     */
    private function attribute(array $condition = self::VIP): string
    {
        return htmlspecialchars((string) json_encode($condition), ENT_QUOTES);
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

    public function test_a_section_reports_its_offsets_value_and_condition(): void
    {
        $open = '<div data-bm-condition="'.$this->attribute().'">';
        $html = '<p>a</p>'.$open.'<p>VIP</p></div><p>b</p>';

        $result = ContentConditions::parse($html);
        $section = $result['sections'][0];

        $this->assertTrue($result['balanced']);
        $this->assertSame(1, $section['number']);
        $this->assertSame(1, $section['depth']);
        $this->assertSame($open, substr($html, $section['open_start'], $section['open_end'] - $section['open_start']));
        $this->assertSame('</div>', substr($html, $section['close_start'], $section['close_end'] - $section['close_start']));
        $this->assertSame($this->attribute(), $section['raw']);
        $this->assertSame(self::VIP, $section['condition']);
        $this->assertNull($section['error']);
    }

    public function test_html_with_no_section_gives_no_section(): void
    {
        $result = ContentConditions::parse('<div><p>Hello {{ name }}</p></div>');

        $this->assertSame([], $result['sections']);
        $this->assertTrue($result['balanced']);
    }

    public function test_an_unquoted_value_is_an_error_and_is_never_read_as_json(): void
    {
        $section = $this->onlySection('<div data-bm-condition=[{"category":"tags"}]>x</div>');

        $this->assertSame('Section 1: put the data-bm-condition value in quotes.', $section['error']);
        $this->assertNull($section['condition']);
    }

    public function test_a_greater_than_sign_in_a_quoted_value_does_not_end_the_tag(): void
    {
        $condition = [['category' => 'tags', 'mode' => 'any', 'values' => ['a>b']]];
        $single = '<div data-bm-condition=\''.json_encode($condition).'\'>x</div>';
        $double = '<div data-bm-condition="'.$this->attribute($condition).'">x</div>';

        foreach ([$single, $double] as $html) {
            $section = $this->onlySection($html);

            $this->assertSame($condition, $section['condition']);
            $this->assertSame(strpos($html, '>x') + 1, $section['open_end']);
        }
    }

    public function test_a_comment_is_one_token_and_its_content_does_nothing(): void
    {
        $result = ContentConditions::parse('<!-- <div data-bm-condition="'.$this->attribute().'"> <div> --><p>x</p>');

        $this->assertSame([], $result['sections']);
        $this->assertTrue($result['balanced']);

        $html = '<div data-bm-condition="'.$this->attribute().'">a<!-- </div> -->b</div>';
        $section = $this->onlySection($html);

        $this->assertSame(strrpos($html, '</div>'), $section['close_start']);
    }

    public function test_script_and_style_text_is_skipped_to_the_close_tag(): void
    {
        $html = '<div data-bm-condition="'.$this->attribute().'">'
            .'<script>var a = "</div><div>";</script>'
            .'<STYLE>/* <div> */ div { color: red }</style >'
            .'<p>x</p></div>';

        $result = ContentConditions::parse($html);

        $this->assertTrue($result['balanced']);
        $this->assertSame(strrpos($html, '</div>'), $result['sections'][0]['close_start']);
    }

    public function test_the_attribute_name_matches_without_case(): void
    {
        $section = $this->onlySection('<div DATA-BM-CONDITION="'.$this->attribute().'">x</div>');

        $this->assertSame(self::VIP, $section['condition']);
    }

    public function test_two_condition_attributes_on_one_div_are_an_error(): void
    {
        $html = '<div data-bm-condition="'.$this->attribute().'" Data-Bm-Condition="[]">x</div>';

        $section = $this->onlySection($html);

        $this->assertSame('Section 1: a section can have only one data-bm-condition attribute.', $section['error']);
        $this->assertNull($section['condition']);
    }

    public function test_a_div_inside_a_quoted_attribute_of_another_tag_does_not_change_the_depth(): void
    {
        $html = '<div data-bm-condition="'.$this->attribute().'"><a title="<div>" data-x=\'</div>\'>x</a></div>';

        $result = ContentConditions::parse($html);

        $this->assertTrue($result['balanced']);
        $this->assertSame(strrpos($html, '</div>'), $result['sections'][0]['close_start']);
    }

    public function test_whitespace_around_the_equals_sign_is_read(): void
    {
        $section = $this->onlySection("<div data-bm-condition \t=\n \"".$this->attribute().'">x</div>');

        $this->assertSame(self::VIP, $section['condition']);
    }

    public function test_upper_case_div_tags_and_a_space_in_the_close_tag_are_read(): void
    {
        $html = '<DIV data-bm-condition="'.$this->attribute().'">x</DIV >';

        $result = ContentConditions::parse($html);

        $this->assertTrue($result['balanced']);
        $this->assertSame(strlen($html), $result['sections'][0]['close_end']);
    }

    public function test_a_self_closing_div_opens_a_div_as_in_a_browser(): void
    {
        $this->assertFalse(ContentConditions::parse('<div/><p>x</p>')['balanced']);
        $this->assertTrue(ContentConditions::parse('<div/><p>x</p></div>')['balanced']);

        $html = '<div data-bm-condition="'.$this->attribute().'"/>x</div>';
        $section = $this->onlySection($html);

        $this->assertSame(strpos($html, '/>x') + 2, $section['open_end']);
        $this->assertSame(strlen($html), $section['close_end']);
    }

    public function test_an_unbalanced_or_early_close_tag_sets_the_balance_flag_to_false(): void
    {
        $this->assertFalse(ContentConditions::parse('</div><div>x</div>')['balanced']);
        $this->assertFalse(ContentConditions::parse('<div>x</div></div>')['balanced']);

        $result = ContentConditions::parse('<div data-bm-condition="'.$this->attribute().'">x');

        $this->assertFalse($result['balanced']);
        $this->assertNull($result['sections'][0]['close_start']);
    }

    public function test_nested_sections_are_numbered_in_the_order_of_their_opening_tags(): void
    {
        $open = '<div data-bm-condition="'.$this->attribute().'">';
        $html = $open.'<div>'.$open.'a</div></div>b</div>'.$open.'c</div>';

        $result = ContentConditions::parse($html);

        $this->assertTrue($result['balanced']);
        $this->assertSame([1, 2, 3], array_column($result['sections'], 'number'));
        $this->assertSame([1, 2, 1], array_column($result['sections'], 'depth'));
        $this->assertSame(strpos($html, '</div>'), $result['sections'][1]['close_start']);
    }

    public function test_hostile_values_give_an_error_and_never_a_condition(): void
    {
        $values = [
            '"x\' onmouseover=\'"' => '<div data-bm-condition="x\' onmouseover=\'">x</div>',
            '"}]' => '<div data-bm-condition=\'"}]\'>x</div>',
            '-->' => '<div data-bm-condition="-->">x</div>',
            'no value' => '<div data-bm-condition>x</div>',
        ];

        foreach ($values as $name => $html) {
            $result = ContentConditions::parse($html);
            $section = $result['sections'][0];

            $this->assertTrue($result['balanced'], $name);
            $this->assertSame('Section 1: the condition is not valid JSON.', $section['error'], $name);
            $this->assertNull($section['condition'], $name);
        }
    }

    public function test_a_tag_cut_off_by_the_end_of_the_html_sets_the_balance_flag_to_false(): void
    {
        $result = ContentConditions::parse('<p>x</p><div data-bm-condition="[{&quot;category&quot;');

        $this->assertFalse($result['balanced']);
        $this->assertSame([], $result['sections']);
    }

    public function test_a_condition_attribute_on_a_tag_that_is_not_a_div_is_counted_as_stray(): void
    {
        $result = ContentConditions::parse('<div><p data-bm-condition="'.$this->attribute().'">x</p></div data-bm-condition="[]">');

        $this->assertSame([], $result['sections']);
        $this->assertSame(2, $result['stray']);
    }
}

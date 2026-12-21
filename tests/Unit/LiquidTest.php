<?php

namespace Tests\Unit;

use App\Support\Liquid;
use App\Support\Liquid\EmailExtension;
use App\Support\Liquid\LimitedFilters;
use App\Support\Liquid\LiquidException;
use App\Support\Liquid\OutputFilters;
use App\Support\Liquid\RenderLimits;
use Keepsuit\Liquid\EnvironmentFactory;
use Keepsuit\Liquid\Exceptions\ArithmeticException;
use Keepsuit\Liquid\Exceptions\InternalException;
use Keepsuit\Liquid\Exceptions\ResourceLimitException;
use Keepsuit\Liquid\Support\Str;
use Keepsuit\Liquid\TagBlock;
use Keepsuit\Liquid\Tags\AssignTag;
use Keepsuit\Liquid\Tags\CaptureTag;
use Keepsuit\Liquid\Tags\DecrementTag;
use Keepsuit\Liquid\Tags\ForTag;
use Keepsuit\Liquid\Tags\IncrementTag;
use Keepsuit\Liquid\Tags\TableRowTag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use stdClass;
use TypeError;

class LiquidTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function plainContent(): array
    {
        return [
            'placeholders' => ['Hi {{ name }} and {{first_name}} in {{ address.city }} {{ first-name }} {{ block.footer }}', true],
            'no placeholder' => ['<p>Hello</p>', true],
            'a tag' => ['{% if vip %}VIP{% endif %}', false],
            'a filter' => ['{{ name | upcase }}', false],
            'two words' => ['{{ first name }}', false],
            'triple braces' => ['{{{ name }}}', false],
            'handlebars' => ['{{#if vip}}VIP{{/if}}', false],
        ];
    }

    #[DataProvider('plainContent')]
    public function test_it_tells_plain_content_from_liquid(string $content, bool $plain): void
    {
        $this->assertSame($plain, Liquid::isPlain($content));
    }

    public function test_it_renders_conditions_loops_and_filters(): void
    {
        $html = Liquid::render(
            '{% if vip == "yes" %}VIP {% endif %}{{ name | upcase }}: {% for item in items %}[{{ item }}]{% endfor %} {{ nickname | default: "friend" }}',
            ['vip' => 'yes', 'name' => 'ann', 'items' => ['a', 'b']],
        );

        $this->assertSame('VIP ANN: [a][b] friend', $html);
    }

    public function test_html_output_is_escaped_and_text_output_is_not(): void
    {
        $data = ['name' => 'Ann <b>&</b> "Q"'];

        $this->assertSame('<p>Ann &lt;b&gt;&amp;&lt;/b&gt; &quot;Q&quot;</p>', Liquid::render('<p>{{ name }}</p>', $data));
        $this->assertSame('<p>ANN &lt;B&gt;&amp;&lt;/B&gt; &quot;Q&quot;</p>', Liquid::render('<p>{% if name %}{{ name | upcase }}{% endif %}</p>', $data));
        $this->assertSame('Hi Ann <b>&</b> "Q"', Liquid::render('Hi {{ name }}', $data, html: false));
    }

    public function test_a_list_prints_as_json_like_the_old_replacement(): void
    {
        $this->assertSame(json_encode(['email', 'café']), Liquid::render('{{ interests }}', ['interests' => ['email', 'café']], html: false));
    }

    public function test_dotted_keys_become_nested_values(): void
    {
        $this->assertSame(
            'Paris / Ann',
            Liquid::render('{{ address.city }} / {{ first-name }}', ['address.city' => 'Paris', 'first-name' => 'Ann'], html: false),
        );
    }

    public function test_a_query_string_after_a_link_variable_gets_the_right_separator(): void
    {
        $html = '<a href="{{ url }}?coupon=X">Buy</a>{% if url %}{% endif %}';

        $this->assertSame('<a href="https://shop.example.com/cart?a=1&amp;b=2&coupon=X">Buy</a>', Liquid::render($html, ['url' => 'https://shop.example.com/cart?a=1&b=2']));
        $this->assertSame('<a href="https://shop.example.com/cart?coupon=X">Buy</a>', Liquid::render($html, ['url' => 'https://shop.example.com/cart']));
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function variableNames(): array
    {
        return [
            'underscore' => ['first_name', true],
            'hyphen' => ['first-name', true],
            'dotted' => ['link.url', true],
            'index' => ['links[0]', false],
        ];
    }

    /**
     * A placeholder is plain only when it is a variable name. The query string
     * separator after a link variable uses the same rule.
     */
    #[DataProvider('variableNames')]
    public function test_plain_placeholders_and_link_separators_use_one_variable_name_rule(string $name, bool $isName): void
    {
        $data = ['first_name' => 'https://a.example?x=1', 'first-name' => 'https://a.example?x=1', 'link.url' => 'https://a.example?x=1', 'links' => ['https://a.example?x=1']];

        $this->assertSame($isName, Liquid::isPlain("{{ {$name} }}"));
        $this->assertSame(
            $isName ? 'https://a.example?x=1&coupon=X' : 'https://a.example?x=1?coupon=X',
            Liquid::render("{{ {$name} }}?coupon=X{% if v %}{% endif %}", $data, html: false),
        );
    }

    public function test_contact_data_cannot_set_the_query_string_separator(): void
    {
        $html = Liquid::render('{{ url }}?a=1{% if x %}{% endif %}', ['url' => 'https://example.com', 'url__qs' => '"><script>']);

        $this->assertSame('https://example.com?a=1', $html);
    }

    public function test_an_assigned_variable_with_the_separator_suffix_is_not_printed_raw(): void
    {
        $html = Liquid::render('{% assign x__qs = name %}[{{ x__qs }}]', ['name' => '<b>']);

        $this->assertSame('[]', $html);
    }

    public function test_entities_from_the_html_editor_are_decoded_inside_liquid_code(): void
    {
        $this->assertSame('<p>many</p>', Liquid::render('<p>{% if count &gt; 1 %}many{% endif %}</p>', ['count' => 5]));
        $this->assertSame('<p>hi there</p>', Liquid::render('<p>hi {{ nickname | default: &quot;there&quot; }}</p>', []));
    }

    public function test_it_reads_no_files(): void
    {
        $this->assertStringContainsString("Unknown tag 'render'", (string) Liquid::error("{% render 'config/app.php' %}"));
        $this->assertStringContainsString("Unknown tag 'include'", (string) Liquid::error("{% include 'config/app.php' %}"));
    }

    public function test_tags_that_print_without_escaping_are_removed(): void
    {
        $this->assertStringContainsString("Unknown tag 'echo'", (string) Liquid::error('{% echo name %}'));
        $this->assertStringContainsString("Unknown tag 'liquid'", (string) Liquid::error("{% liquid\necho name %}"));
        $this->assertStringContainsString("Unknown tag 'cycle'", (string) Liquid::error("{% cycle name, 'b' %}"));
        $this->assertStringContainsString("Unknown tag 'ifchanged'", (string) Liquid::error('{% ifchanged %}{{ name }}{% endifchanged %}'));
    }

    /**
     * A template for each tag with a body. Each `{{ name }}` in a body must
     * print escaped in HTML. A new block tag of the engine fails the test
     * below until it gets a template here.
     *
     * @var array<string, string>
     */
    private const BLOCK_TAG_TEMPLATES = [
        'capture' => '{% capture x %}{{ name }}{% endcapture %}{{ x }}',
        'case' => '{% case 1 %}{% when 1 %}{{ name }}{% endcase %}{% case 2 %}{% when 1 %}{% else %}{{ name }}{% endcase %}',
        'doc' => '{% doc %}{{ name }}{% enddoc %}',
        'for' => '{% for i in (1..2) %}{{ name }}{% endfor %}{% for i in empty %}{% else %}{{ name }}{% endfor %}',
        'if' => '{% if true %}{{ name }}{% endif %}{% if false %}{% elsif true %}{{ name }}{% endif %}{% if false %}{% else %}{{ name }}{% endif %}',
        'raw' => '{% raw %}{{ name }}{% endraw %}',
        'tablerow' => '{% tablerow i in (1..2) %}{{ name }}{% endtablerow %}',
        'unless' => '{% unless false %}{{ name }}{% endunless %}{% unless true %}{% else %}{{ name }}{% endunless %}',
    ];

    public function test_every_block_tag_that_is_not_removed_escapes_its_body(): void
    {
        $data = ['name' => '<script>x</script>'];

        foreach (EnvironmentFactory::new()->build()->tagRegistry->all() as $tag => $class) {
            if (! is_subclass_of($class, TagBlock::class) || str_contains((string) Liquid::error("{% {$tag} %}"), "Unknown tag '{$tag}'")) {
                continue;
            }

            $this->assertArrayHasKey($tag, self::BLOCK_TAG_TEMPLATES, "Add a template for the block tag '{$tag}'.");

            $html = Liquid::render(self::BLOCK_TAG_TEMPLATES[$tag], $data);

            $this->assertStringNotContainsString('<script>', $html, "The tag '{$tag}' prints its body without escaping.");

            // `capture` escapes the body, and the output of the captured value escapes it again.
            if ($tag !== 'capture') {
                $this->assertStringNotContainsString('&amp;lt;', $html, "The tag '{$tag}' escapes its body two times.");
            }
        }
    }

    public function test_data_cannot_hold_a_php_object(): void
    {
        $object = new stdClass;
        $object->secret = 'hidden';

        $this->assertSame('[]', Liquid::render('[{{ user.secret }}]', ['user' => $object], html: false));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function refusedRanges(): array
    {
        return [
            '1001 values' => ['{% for i in (1..1001) %}x{% endfor %}'],
            '5000 values' => ['{% for i in (1..5000) %}x{% endfor %}'],
            'a huge range' => ['{% for i in (1..99999999) %}x{% endfor %}'],
            'a variable end' => ['{% for i in (1..n) %}x{% endfor %}'],
            'a variable start' => ['{% for i in (n..5) %}x{% endfor %}'],
            'an assigned range' => ['{% assign r = (1..5000) %}'],
            'a range in an output' => ['{{ (1..5000) | join: "," }}'],
            'a range in a tablerow' => ['{% tablerow i in (1..5000) %}x{% endtablerow %}'],
        ];
    }

    #[DataProvider('refusedRanges')]
    public function test_a_large_or_variable_range_is_refused(string $content): void
    {
        $this->assertStringContainsString('A range must use two whole numbers and hold 1000 numbers or less', (string) Liquid::error($content));
    }

    public function test_a_range_of_1000_values_renders(): void
    {
        $this->assertNull(Liquid::error('{% for i in (1..1000) %}x{% endfor %}'));
        $this->assertSame(1000, strlen(Liquid::render('{% for i in (1..1000) %}x{% endfor %}', [])));
    }

    public function test_the_render_limits_match_the_plan(): void
    {
        $this->assertSame(2.0, Liquid::MAX_RENDER_SECONDS);
        $this->assertSame(524288, Liquid::MAX_OUTPUT_BYTES);
        $this->assertSame(100000, Liquid::MAX_RENDER_SCORE);
        $this->assertSame(1000, Liquid::MAX_RANGE_LENGTH);
    }

    public function test_output_up_to_the_byte_limit_renders_and_output_past_it_stops(): void
    {
        $loop = fn (int $times): string => '{% for i in (1..'.$times.') %}{{ text }}{% endfor %}';
        $data = ['text' => str_repeat('a', 1000)];

        $this->assertSame(500000, strlen(Liquid::render($loop(500), $data)));

        $failure = $this->renderFailure($loop(600), $data);

        $this->assertSame('Liquid error. Correct the content and send again.', $failure->getMessage());
        $this->assertInstanceOf(ResourceLimitException::class, $failure->getPrevious());
    }

    /**
     * Each case makes a filter result longer than the output limit. The
     * inputs are small enough that the case does not use much memory.
     *
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function growingFilters(): array
    {
        $text = str_repeat('a', 300000);

        return [
            'append' => ['{{ text | append: text | size }}', ['text' => $text]],
            'prepend' => ['{{ text | prepend: text | size }}', ['text' => $text]],
            'replace' => ['{{ text | replace: "a", "aa" | size }}', ['text' => $text]],
            'replace with no search' => ['{{ "abc" | replace: "", text | size }}', ['text' => $text]],
            'remove' => ['{{ text | append: text | remove: "b" | size }}', ['text' => $text]],
            'replace_first' => ['{{ text | replace_first: "a", text | size }}', ['text' => $text]],
            'replace_last' => ['{{ text | replace_last: "a", text | size }}', ['text' => $text]],
            'join' => ['{{ list | join: text | size }}', ['list' => ['a', 'b', 'c'], 'text' => $text]],
            'concat' => ['{{ list | concat: list | size }}', ['list' => range(1, 300000)]],
            'escape' => ['{{ text | escape | size }}', ['text' => str_repeat('&', 120000)]],
            'h' => ['{{ text | h | size }}', ['text' => str_repeat('&', 120000)]],
            'escape_once' => ['{{ text | escape_once | size }}', ['text' => str_repeat('<', 150000)]],
            'newline_to_br' => ['{{ text | newline_to_br | size }}', ['text' => str_repeat("\n", 80000)]],
            'url_encode' => ['{{ text | url_encode | size }}', ['text' => str_repeat('%', 200000)]],
            'base64_encode' => ['{{ text | base64_encode | size }}', ['text' => str_repeat('a', 400000)]],
            'base64_url_safe_encode' => ['{{ text | base64_url_safe_encode | size }}', ['text' => str_repeat('a', 400000)]],
            'in an assign' => ['{% assign x = text | append: text | size %}{{ x }}', ['text' => $text]],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('growingFilters')]
    public function test_a_filter_result_past_the_output_limit_stops_the_render(string $content, array $data): void
    {
        $failure = $this->renderFailure($content, $data);

        $this->assertSame('Liquid error. Correct the content and send again.', $failure->getMessage());
        $this->assertInstanceOf(ResourceLimitException::class, $failure->getPrevious());
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function filtersThatExhaustMemory(): array
    {
        return [
            'a short replace chain' => [
                '{{ "'.str_repeat('a', 40).'" | replace: "a", "AAAA"'.str_repeat(' | replace: "A", "AAAA"', 14).' | size }}',
                [],
            ],
            'one replace with a long text' => ['{{ text | replace: "a", text }}', ['text' => str_repeat('a', 300000)]],
            'a join of many long texts' => ['{{ list | join: "" }}', ['list' => array_fill(0, 2000, str_repeat('a', 300000))]],
        ];
    }

    /**
     * Without a check before the filter runs, each case ends PHP with a fatal
     * memory error that no catch can stop.
     *
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('filtersThatExhaustMemory')]
    public function test_a_filter_that_would_exhaust_memory_stops_first(string $content, array $data): void
    {
        $memoryLimit = ini_get('memory_limit');
        ini_set('memory_limit', '128M');

        try {
            $failure = $this->renderFailure($content, $data);
        } finally {
            ini_set('memory_limit', (string) $memoryLimit);
        }

        $this->assertSame('Liquid error. Correct the content and send again.', $failure->getMessage());
        $this->assertInstanceOf(ResourceLimitException::class, $failure->getPrevious());
    }

    public function test_a_contact_value_longer_than_the_output_limit_is_cut(): void
    {
        $this->assertSame('524288', Liquid::render('{{ text | size }}', ['text' => str_repeat('a', 524388)]));
        $this->assertSame('262144', Liquid::render('{{ text | size }}', ['text' => str_repeat('é', 262200)]));
        $this->assertSame('262144', Liquid::render('{{ list.first | size }}', ['list' => [str_repeat('é', 262200)]]));
    }

    /**
     * The arguments of each standard filter that LimitedFilters does not
     * limit. A filter is in this list only when its result is never much
     * longer than its input.
     *
     * @var array<string, string>
     */
    private const UNLIMITED_FILTER_ARGUMENTS = [
        'abs' => '', 'at_least' => ': 1', 'at_most' => ': 1', 'base64_decode' => '', 'base64_url_safe_encode' => '',
        'base64_url_safe_decode' => '', 'capitalize' => '', 'ceil' => '', 'compact' => '', 'date' => ': "%Y-%m-%d %H:%M:%S"',
        'default' => ': "x"', 'divided_by' => ': 2', 'downcase' => '', 'h' => '', 'first' => '', 'floor' => '', 'last' => '',
        'map' => ': "a"', 'minus' => ': 1', 'modulo' => ': 2', 'plus' => ': 1', 'remove' => ': "a"', 'remove_first' => ': "a"',
        'remove_last' => ': "a"', 'reverse' => '', 'round' => ': 2', 'size' => '', 'slice' => ': 0, 600000', 'sort' => '',
        'sort_natural' => '', 'split' => ': ""', 'strip' => '', 'lstrip' => '', 'rstrip' => '', 'squish' => '',
        'strip_html' => '', 'strip_newlines' => '', 'sum' => '', 'times' => ': 2', 'truncate' => ': 600000, "..."',
        'truncatewords' => ': 600000', 'uniq' => '', 'upcase' => '', 'url_decode' => '', 'where' => ': "a"',
        'reject' => ': "a"', 'has' => ': "a"', 'find' => ': "a"', 'find_index' => ': "a"',
    ];

    /**
     * Each registered filter outside LimitedFilters and OutputFilters runs on
     * a list and a text at the output limit. It must give a result inside the
     * limit or a LiquidException, never a fatal error. A new engine filter
     * fails this test until it is in LimitedFilters or in the list above.
     */
    public function test_each_filter_without_a_length_limit_stays_inside_the_limit_on_large_input(): void
    {
        $limited = [];

        foreach ([LimitedFilters::class, OutputFilters::class] as $class) {
            foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->getDeclaringClass()->getName() === $class) {
                    $limited[] = Str::snake($method->getName());
                }
            }
        }

        $filters = array_diff(EnvironmentFactory::new()->addExtension(new EmailExtension(true))->build()->filterRegistry->all(), $limited);
        $values = ['list' => range(1, Liquid::MAX_OUTPUT_BYTES), 'text' => str_repeat("a b\n", Liquid::MAX_OUTPUT_BYTES / 4)];

        foreach ($filters as $filter) {
            $this->assertArrayHasKey($filter, self::UNLIMITED_FILTER_ARGUMENTS, "Limit the filter '{$filter}' in LimitedFilters, or add it to the list.");

            foreach ($values as $name => $value) {
                try {
                    $size = Liquid::render("{{ value | {$filter}".self::UNLIMITED_FILTER_ARGUMENTS[$filter].' | size }}', ['value' => $value], html: false);
                } catch (LiquidException) {
                    continue;
                }

                $this->assertLessThanOrEqual(Liquid::MAX_OUTPUT_BYTES, (int) $size, "The filter '{$filter}' on a large {$name} gives a result past the limit.");
            }
        }
    }

    public function test_html_output_escapes_after_all_author_filters(): void
    {
        $data = ['name' => '<script>alert("x")</script> & co'];

        $this->assertSame(
            '<p>&lt;SCRIPT&gt;ALERT(&quot;X&quot;)&lt;/SCRIPT&gt; &amp; COx</p>',
            Liquid::render('<p>{{ name | upcase | append: "x" }}</p>', $data),
        );
        $this->assertSame(
            '<SCRIPT>ALERT("X")</SCRIPT> & COx',
            Liquid::render('{{ name | upcase | append: "x" }}', $data, html: false),
        );
    }

    public function test_the_parse_cache_keeps_html_and_text_mode_apart(): void
    {
        $data = ['name' => '<b>Ann</b>'];

        $this->assertSame('&lt;b&gt;Ann&lt;/b&gt;', Liquid::render('{{ name }}', $data));
        $this->assertSame('<b>Ann</b>', Liquid::render('{{ name }}', $data, html: false));
        $this->assertSame('&lt;b&gt;Ann&lt;/b&gt;', Liquid::render('{{ name }}', $data));
    }

    public function test_the_parse_cache_key_is_the_mode_and_a_sha256_hash_of_the_source(): void
    {
        $source = '{% if vip %}VIP{% endif %} cache key';

        Liquid::render($source, [], html: false);

        $keys = array_keys((new ReflectionProperty(Liquid::class, 'templates'))->getValue());

        $this->assertContains('text:'.hash('sha256', $source), $keys);
    }

    public function test_unicode_comes_out_exactly(): void
    {
        $value = "José 😀 שלום Cafe\u{0301}";
        $argument = " — ñandú 🎉 مرحبا n\u{0303}";
        $template = 'Olá {{ name | append: "'.$argument.'" }} ✓';

        $this->assertSame("Olá {$value}{$argument} ✓", Liquid::render($template, ['name' => $value]));
        $this->assertSame("Olá {$value}{$argument} ✓", Liquid::render($template, ['name' => $value], html: false));
    }

    public function test_a_loop_that_renders_too_much_stops(): void
    {
        $failure = $this->renderFailure('{% for a in list %}{% for b in list %}{{ b }}{% endfor %}{% endfor %}', ['list' => range(1, 400)]);

        $this->assertSame('Liquid error. Correct the content and send again.', $failure->getMessage());
        $this->assertInstanceOf(ResourceLimitException::class, $failure->getPrevious());
    }

    public function test_a_render_that_runs_past_its_time_limit_stops(): void
    {
        $limits = new RenderLimits(seconds: 0.0, renderLength: 100, renderScore: 100, assignScore: 100);

        $this->expectException(ResourceLimitException::class);

        $limits->incrementRenderScore();
    }

    public function test_an_unknown_filter_is_an_error(): void
    {
        $this->assertStringContainsString('nofilter', (string) Liquid::error('{{ name | nofilter }}'));
        $this->assertStringContainsString('nofilter', (string) Liquid::error('{% assign x = name | nofilter %}'));
    }

    public function test_a_syntax_error_has_a_readable_message(): void
    {
        $this->assertStringStartsWith('The Liquid code has an error', (string) Liquid::error("<p>a</p>\n{% if vip %}VIP"));
        $this->assertNull(Liquid::error('Hi {{ 1st_order }}'));
    }

    public function test_a_render_error_has_the_fixed_text_with_its_line(): void
    {
        $failure = $this->renderFailure("<p>a</p>\n<p>b</p>\n{% assign x = 10 | divided_by: 0 %}");

        $this->assertSame('Liquid error on line 3. Correct the content and send again.', $failure->getMessage());
        $this->assertSame(3, $failure->lineNumber);
        $this->assertInstanceOf(ArithmeticException::class, $failure->getPrevious());
        $this->assertStringContainsString('divided by 0', $failure->getPrevious()->getMessage());
    }

    public function test_a_render_error_with_no_line_has_the_fixed_text_without_a_line(): void
    {
        $failure = $this->renderFailure('{{ 10 | divided_by: 0 }}');

        $this->assertSame('Liquid error. Correct the content and send again.', $failure->getMessage());
        $this->assertNull($failure->lineNumber);
        $this->assertInstanceOf(ArithmeticException::class, $failure->getPrevious());
    }

    public function test_a_type_error_in_a_filter_has_the_fixed_text_and_no_contact_value(): void
    {
        $failure = $this->renderFailure('{{ interests | date: "%Y" }}', ['interests' => ['secret-value']]);

        $this->assertSame('Liquid error. Correct the content and send again.', $failure->getMessage());
        $this->assertStringNotContainsString('secret-value', $failure->getMessage());
        $this->assertInstanceOf(InternalException::class, $failure->getPrevious());
        $this->assertInstanceOf(TypeError::class, $failure->getPrevious()->getPrevious());
    }

    public function test_a_refused_tag_at_render_has_the_fixed_text(): void
    {
        $failure = $this->renderFailure('{% for i in (1..5000) %}x{% endfor %}');

        $this->assertSame('Liquid error. Correct the content and send again.', $failure->getMessage());
        $this->assertStringContainsString('A range must use two whole numbers', $failure->getPrevious()->getMessage());
    }

    /**
     * @return array<string, array{0: class-string, 1: string, 2: string, 3: list<string>}>
     */
    public static function tagsThatSetAVariable(): array
    {
        return [
            'assign' => [AssignTag::class, 'to', '{% assign x = 1 %}{{ x }}{{ name }}', ['name']],
            'capture' => [CaptureTag::class, 'to', '{% capture x %}a{% endcapture %}{{ x }}{{ name }}', ['name']],
            'for' => [ForTag::class, 'variableName', '{% for x in items %}{{ x }}{% endfor %}{{ name }}', ['items', 'name']],
            'tablerow' => [TableRowTag::class, 'variableName', '{% tablerow x in items %}{{ x }}{% endtablerow %}{{ name }}', ['items', 'name']],
            'increment' => [IncrementTag::class, 'variableName', '{% increment x %}{{ x }}{{ name }}', ['name']],
            'decrement' => [DecrementTag::class, 'variableName', '{% decrement x %}{{ x }}{{ name }}', ['name']],
        ];
    }

    /**
     * TemplateInspector reads the variable name from a private property of
     * the engine tag. If an upgrade of keepsuit/liquid renames the property,
     * this test fails.
     *
     * @param  class-string  $tag
     * @param  list<string>  $variables
     */
    #[DataProvider('tagsThatSetAVariable')]
    public function test_a_variable_that_a_tag_sets_is_not_a_contact_variable(string $tag, string $property, string $content, array $variables): void
    {
        $this->assertTrue(property_exists($tag, $property), "{$tag} has no property \${$property}.");
        $this->assertSame($variables, Liquid::variables($content));
    }

    public function test_it_lists_the_contact_variables_of_the_content(): void
    {
        $variables = Liquid::variables(
            '{% assign greeting = "Hi" %}{% capture note %}x{% endcapture %}'
            .'{{ greeting }} {{ name | upcase }} {{ address.city }} {% if vip %}{{ items.size }}{% endif %}'
            .'{% for item in items %}{{ item.title }} {{ forloop.index }}{% endfor %}'
            .'{{ unsubscribe_url }} {{ postal_address }} {{ profile.links[0] }} {{ profile }} {{ note }}',
        );

        $this->assertSame(['address.city', 'items', 'name', 'postal_address', 'profile', 'unsubscribe_url', 'vip'], $variables);
    }

    public function test_only_the_condition_variable_and_its_paths_are_not_contact_variables(): void
    {
        $variables = Liquid::contactVariables('{{ bm_conditionfoo }} {{ bm_condition_x }} {% if bm_condition.c_a %}{% endif %} {{ name }}');

        $this->assertSame(['bm_condition_x', 'bm_conditionfoo', 'name'], $variables);
        $this->assertSame([], Liquid::contactVariables('{{ bm_condition }}'));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function renderFailure(string $content, array $data = []): LiquidException
    {
        try {
            Liquid::render($content, $data);
        } catch (LiquidException $exception) {
            return $exception;
        }

        $this->fail('The render did not fail.');
    }
}

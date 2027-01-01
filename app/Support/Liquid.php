<?php

namespace App\Support;

use App\Support\Liquid\EmailExtension;
use App\Support\Liquid\LiquidException;
use App\Support\Liquid\RenderLimits;
use App\Support\Liquid\TemplateData;
use App\Support\Liquid\TemplateInspector;
use Keepsuit\Liquid\Environment;
use Keepsuit\Liquid\EnvironmentFactory;
use Keepsuit\Liquid\Exceptions\LiquidException as EngineException;
use Keepsuit\Liquid\ParsedTemplate;
use Throwable;

/**
 * The Liquid engine of email content: subjects, preview texts and bodies.
 *
 * Content is not trusted. The engine has no file system, so `render` and
 * `include` cannot read a file. The data holds only text, numbers and lists,
 * never a PHP object. Each render has a time limit, an output limit and a
 * limit on loops. In HTML, each `{{ }}` output is escaped, so contact data
 * cannot add markup.
 *
 * Content that uses only `{{ name }}` placeholders is "plain". The send code
 * from before Liquid still renders plain content, so its output stays the same.
 */
class Liquid
{
    public const MAX_OUTPUT_BYTES = 524288;

    public const MAX_RENDER_SCORE = 100000;

    public const MAX_RENDER_SECONDS = 2.0;

    public const MAX_RANGE_LENGTH = 1000;

    /**
     * A variable name in a `{{ name }}` placeholder, as a regex part. Plain
     * content, the query string separator and its output use this one rule.
     */
    public const VARIABLE_NAME = '[A-Za-z0-9_.-]+';

    /**
     * Conditional sections read variables with this prefix. The send sets
     * them, so they are never template fields.
     */
    public const CONDITION_VARIABLE_PREFIX = 'bm_condition';

    /**
     * `render` reads files. `echo`, `liquid`, `cycle` and `ifchanged` print
     * values that the output escaping does not see.
     *
     * @var list<string>
     */
    private const REMOVED_TAGS = ['render', 'echo', 'liquid', 'cycle', 'ifchanged'];

    private const MAX_CACHED_TEMPLATES = 64;

    /**
     * @var array<string, Environment>
     */
    private static array $environments = [];

    /**
     * @var array<string, ParsedTemplate>
     */
    private static array $templates = [];

    /**
     * True when each `{{ }}` of the content is a `{{ name }}` placeholder and
     * the content has no `{% %}` tag.
     */
    public static function isPlain(string $content): bool
    {
        if (str_contains($content, '{%')) {
            return false;
        }

        preg_match_all('/\{\{.*?\}\}/s', $content, $matches);

        foreach ($matches[0] as $output) {
            if (preg_match('/^\{\{\s*'.self::VARIABLE_NAME.'\s*\}\}$/', $output) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * Render the content with the template data of one contact. The keys of
     * the data can be paths, for example `address.city`.
     *
     * Each failure, also a PHP error inside a filter, comes out as a
     * `LiquidException` with a fixed text. The engine error is its previous.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws LiquidException
     */
    public static function render(string $content, array $data, bool $html = true): string
    {
        try {
            $nested = TemplateData::nest(array_filter($data, fn (string|int $key): bool => ! self::isConditionVariable((string) $key), ARRAY_FILTER_USE_KEY));

            // Only the send sets the condition results, under the exact key
            // bm_condition. They are written last, so no other key changes them.
            $nested[self::CONDITION_VARIABLE_PREFIX] = array_filter((array) ($data[self::CONDITION_VARIABLE_PREFIX] ?? []), fn (mixed $result): bool => $result === true);

            return self::parse($content, $html)->render(self::environment($html)->newRenderContext(
                data: $nested,
                resourceLimits: new RenderLimits(self::MAX_RENDER_SECONDS, self::MAX_OUTPUT_BYTES, self::MAX_RENDER_SCORE, self::MAX_OUTPUT_BYTES),
            ));
        } catch (Throwable $exception) {
            throw new LiquidException($exception instanceof EngineException ? $exception->lineNumber : null, $exception);
        }
    }

    /**
     * A message for the author when the content is not valid Liquid. Plain
     * content is always valid.
     */
    public static function error(string $content): ?string
    {
        if (self::isPlain($content)) {
            return null;
        }

        try {
            self::parse($content, html: true);
        } catch (EngineException $exception) {
            return $exception->lineNumber
                ? "The Liquid code has an error on line {$exception->lineNumber}: {$exception->getMessage()}"
                : "The Liquid code has an error: {$exception->getMessage()}";
        }

        return null;
    }

    /**
     * The content with each `{{ }}` output and each `{% %}` tag removed. The
     * text between them stays. Invalid Liquid is removed by token, not parsed,
     * so this never throws.
     */
    public static function strip(string $content): string
    {
        return preg_replace('/\{\{.*?\}\}|\{%.*?%\}/s', '', $content) ?? $content;
    }

    /**
     * The variables that the content reads, as paths like `name` or
     * `address.city`. Loop variables and assigned variables are not in the
     * list.
     *
     * @return list<string>
     *
     * @throws EngineException
     */
    public static function variables(string $content): array
    {
        return TemplateInspector::variables(self::parse($content, html: true));
    }

    /**
     * The variables that contact data fills for the content: the result of
     * variables() without the variables of conditional sections. Null when
     * the content does not parse as Liquid. Message and the variable
     * detection both read it, so they list the same fields.
     *
     * @return list<string>|null
     */
    public static function contactVariables(string $content): ?array
    {
        try {
            $names = self::variables($content);
        } catch (EngineException) {
            return null;
        }

        return array_values(array_filter($names, fn (string $name): bool => ! self::isConditionVariable($name)));
    }

    /**
     * True for `bm_condition` and each path under it. Only the send sets
     * these variables. Contact data and author defaults never do.
     */
    public static function isConditionVariable(string $name): bool
    {
        return $name === self::CONDITION_VARIABLE_PREFIX || str_starts_with($name, self::CONDITION_VARIABLE_PREFIX.'.');
    }

    /**
     * How many times the HTML content reads each `bm_condition` path, or
     * null when the content does not parse as Liquid.
     *
     * @return array<string, int>|null
     */
    public static function conditionReads(string $content): ?array
    {
        try {
            return TemplateInspector::conditionReads(self::parse($content, html: true));
        } catch (EngineException) {
            return null;
        }
    }

    /**
     * @throws EngineException
     */
    private static function parse(string $content, bool $html): ParsedTemplate
    {
        $source = self::prepare($content, $html);
        $key = ($html ? 'html:' : 'text:').hash('sha256', $source);

        if (isset(self::$templates[$key])) {
            return self::$templates[$key];
        }

        $template = self::environment($html)->parseString($source);
        TemplateInspector::assertSafe($template, self::environment($html));

        if (count(self::$templates) >= self::MAX_CACHED_TEMPLATES) {
            array_shift(self::$templates);
        }

        return self::$templates[$key] = $template;
    }

    /**
     * The HTML editor stores `>` as `&gt;` and a quote as `&quot;`. Inside a
     * Liquid delimiter, they are code, so they are decoded before the parse.
     * A query string after a link variable gets the separator of the old
     * replacement: `?`, or `&` when the value already has a query string.
     */
    private static function prepare(string $content, bool $html): string
    {
        if ($html) {
            $content = preg_replace_callback(
                '/\{\{.*?\}\}|\{%.*?%\}/s',
                fn (array $match): string => str_replace("\u{00A0}", ' ', html_entity_decode($match[0], ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                $content,
            ) ?? $content;
        }

        return preg_replace_callback(
            '/\{\{\s*('.self::VARIABLE_NAME.')\s*\}\}\?(?=[\w.~%\-\[\]]+=)/',
            fn (array $match): string => '{{ '.$match[1].' }}{{ '.$match[1].QueryStringJoiner::SEPARATOR_SUFFIX.' }}',
            $content,
        ) ?? $content;
    }

    private static function environment(bool $html): Environment
    {
        $key = $html ? 'html' : 'text';

        if (isset(self::$environments[$key])) {
            return self::$environments[$key];
        }

        $environment = EnvironmentFactory::new()
            ->setRethrowErrors(true)
            ->setStrictVariables(false)
            ->setStrictFilters(true)
            ->addExtension(new EmailExtension($html))
            ->build();

        foreach (self::REMOVED_TAGS as $tag) {
            $environment->tagRegistry->delete($tag);
        }

        return self::$environments[$key] = $environment;
    }
}

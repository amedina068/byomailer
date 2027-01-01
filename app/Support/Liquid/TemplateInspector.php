<?php

namespace App\Support\Liquid;

use App\Support\Liquid;
use Generator;
use Keepsuit\Liquid\Contracts\HasParseTreeVisitorChildren;
use Keepsuit\Liquid\Environment;
use Keepsuit\Liquid\Exceptions\SyntaxException;
use Keepsuit\Liquid\Exceptions\UndefinedFilterException;
use Keepsuit\Liquid\Nodes\Node;
use Keepsuit\Liquid\Nodes\RangeLookup;
use Keepsuit\Liquid\Nodes\Variable;
use Keepsuit\Liquid\Nodes\VariableLookup;
use Keepsuit\Liquid\ParsedTemplate;
use Keepsuit\Liquid\Tags\AssignTag;
use Keepsuit\Liquid\Tags\CaptureTag;
use Keepsuit\Liquid\Tags\ForTag;
use Keepsuit\Liquid\Tags\IncrementTag;
use Keepsuit\Liquid\Tags\TableRowTag;

/**
 * Reads the parse tree of a template: the variables that it reads, and the
 * checks that the sandbox runs before a template is used.
 */
class TemplateInspector
{
    /**
     * The variables that the template reads, as paths like `name` or
     * `address.city`. Loop variables and assigned variables are not in the
     * list.
     *
     * @return list<string>
     */
    public static function variables(ParsedTemplate $template): array
    {
        $paths = [];
        $bound = ['forloop', 'tablerowloop', 'block'];

        foreach (self::nodes($template->root) as $node) {
            if ($node instanceof VariableLookup) {
                $paths[] = self::path($node);
            } elseif ($name = self::boundName($node)) {
                $bound[] = $name;
            }
        }

        $paths = array_values(array_unique(array_filter(
            $paths,
            fn (string $path): bool => ! in_array(explode('.', $path)[0], $bound, true),
        )));

        // A list of `address` and `address.city` reads `address` only. The
        // value of `address` already holds the city.
        $paths = array_filter($paths, fn (string $path): bool => ! collect($paths)->contains(
            fn (string $other): bool => str_starts_with($path, $other.'.'),
        ));

        sort($paths);

        return $paths;
    }

    /**
     * How many times the template reads each path under `bm_condition`. A
     * path in raw or comment text is not a read.
     *
     * @return array<string, int>
     */
    public static function conditionReads(ParsedTemplate $template): array
    {
        $reads = [];

        foreach (self::nodes($template->root) as $node) {
            if ($node instanceof VariableLookup && $node->name === Liquid::CONDITION_VARIABLE_PREFIX) {
                $path = self::path($node);
                $reads[$path] = ($reads[$path] ?? 0) + 1;
            }
        }

        ksort($reads);

        return $reads;
    }

    /**
     * @throws SyntaxException
     * @throws UndefinedFilterException
     */
    public static function assertSafe(ParsedTemplate $template, Environment $environment): void
    {
        foreach (self::nodes($template->root) as $node) {
            if ($node instanceof RangeLookup && ! self::isSmallRange($node)) {
                throw new SyntaxException('A range must use two whole numbers and hold '.Liquid::MAX_RANGE_LENGTH.' numbers or less, for example (1..5).');
            }

            if ($node instanceof Variable) {
                foreach ($node->filters as [$filter]) {
                    if (! $environment->filterRegistry->has($filter)) {
                        throw new UndefinedFilterException($filter);
                    }
                }
            }
        }
    }

    /**
     * Each node of the parse tree, with the expressions inside the tags.
     *
     * @return Generator<int, mixed>
     */
    public static function nodes(mixed $node): Generator
    {
        yield $node;

        $children = match (true) {
            $node instanceof HasParseTreeVisitorChildren => $node->parseTreeVisitorChildren(),
            $node instanceof Node => $node->children(),
            is_array($node) => $node,
            default => [],
        };

        foreach ($children as $child) {
            yield from self::nodes($child);
        }
    }

    private static function isSmallRange(RangeLookup $range): bool
    {
        return is_int($range->start) && is_int($range->end)
            && abs($range->end - $range->start) < Liquid::MAX_RANGE_LENGTH;
    }

    private static function path(VariableLookup $lookup): string
    {
        $path = $lookup->name;

        foreach ($lookup->lookups as $key) {
            if (! is_string($key) || in_array($key, VariableLookup::FILTER_METHODS, true)) {
                break;
            }

            $path .= '.'.$key;
        }

        return $path;
    }

    /**
     * The variable that a tag sets, for example `item` in `{% for item in list %}`.
     */
    private static function boundName(mixed $node): ?string
    {
        // The engine has no getter, so the closures read a private property. LiquidTest locks the names.
        return match (true) {
            $node instanceof AssignTag, $node instanceof CaptureTag => (fn (): string => $this->to)->call($node),
            $node instanceof ForTag, $node instanceof TableRowTag,
            $node instanceof IncrementTag => (fn (): string => $this->variableName)->call($node),
            default => null,
        };
    }
}

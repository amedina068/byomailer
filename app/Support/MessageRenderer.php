<?php

namespace App\Support;

use App\Models\Message;
use App\Rules\SafeHtml;
use App\Support\Liquid\LiquidException;
use RuntimeException;

/**
 * Renders the parts of one message: it finds the template fields, chooses
 * between Liquid and the replacement from before Liquid, and compiles the
 * conditional sections. Each Message has one renderer, so the parse and
 * compile results last as long as the message instance.
 *
 * @phpstan-import-type Section from ContentConditions
 */
class MessageRenderer
{
    /**
     * @var list<string>|null
     */
    private ?array $templateParts = null;

    /**
     * The compiled HTML for each HTML source, so a send compiles it one time
     * and not one time for each contact. The array belongs to the message.
     *
     * @var array<string, string>
     */
    private array $compiled;

    /**
     * @param  array<string, string>  $compiled
     */
    public function __construct(private Message $message, array &$compiled)
    {
        $this->compiled = &$compiled;
    }

    /**
     * A send asks for the fields once for each contact. The renderer keeps
     * the result, so the template is parsed one time for each instance.
     *
     * @return array<int, string>
     */
    public function templateFields(): array
    {
        return once(function (): array {
            if ($this->usesLiquid()) {
                return collect($this->templateParts())
                    ->flatMap(fn (string $part): array => Liquid::contactVariables($part) ?? [])
                    ->unique()
                    ->values()
                    ->all();
            }

            $message = $this->message;
            $haystack = $this->withBlocksExpanded(
                $message->body()
                .' '.($message->currentTemplate() ? $message->composedHtml() : '')
                .' '.((string) $message->subject)
                .' '.((string) $message->preview_text)
            );

            if (trim($haystack) === '') {
                return [];
            }

            preg_match_all('/\{\{\s*([A-Za-z0-9_.-]+)\s*\}\}/', $haystack, $matches);

            return collect($matches[1])
                ->map(fn (string $match) => trim($match))
                ->filter()
                ->reject(fn (string $field): bool => str_starts_with($field, 'block.'))
                ->unique()
                ->values()
                ->all();
        });
    }

    /**
     * True when the message uses Liquid code and each part of it is valid
     * Liquid. Plain `{{ name }}` content and content that is not valid Liquid
     * keep the replacement from before Liquid, so they send the same as before.
     * A message that was stored before Liquid also keeps it, until an author
     * changes the content (`legacy_placeholders`).
     * A conditional section is always Liquid, because the old replacement
     * shows the section to every contact.
     */
    public function usesLiquid(): bool
    {
        return once(function (): bool {
            $parts = $this->templateParts();

            if ($this->hasConditionalSections()) {
                return true;
            }

            if ($this->message->legacy_placeholders || Liquid::isPlain(implode("\n", $parts))) {
                return false;
            }

            // Each part must parse, a plain part too: `{{ 1st_url }}` is plain
            // but not valid Liquid.
            return collect($parts)->every(fn (string $part): bool => Liquid::contactVariables($part) !== null);
        });
    }

    /**
     * Render one part of the message with the template data of a contact.
     * Text parts (the subject, the preview text and the text body) are not
     * escaped. The HTML part escapes each value.
     *
     * HTML with a section always renders through Liquid, so the section is
     * hidden. For example, the message cannot expand an old block with a
     * section when it has no client, but the mailable can. Only a compiled
     * section reads bm_condition, so a text part that reads it fails.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws LiquidException
     */
    public function render(string $content, array $data, bool $html = true): string
    {
        if (! $html && str_contains($content, Liquid::CONDITION_VARIABLE_PREFIX) && (Liquid::conditionReads($content) ?? []) !== []) {
            throw new LiquidException(null, new RuntimeException('A text part reads bm_condition.'), LiquidException::SECTION_NOT_READABLE);
        }

        if ($this->usesLiquid() || ($html && ContentConditions::mentions($content))) {
            $rendered = Liquid::render($html ? ($this->compiled[$content] ??= ContentConditions::compile($content)) : $content, $data, $html);
            $violation = $html ? SafeHtml::violation($rendered) : null;

            // Liquid or contact data can join safe parts into a forbidden
            // shape that no save check sees, so the rendered HTML is checked.
            if ($violation !== null) {
                throw new LiquidException(null, new RuntimeException(str_replace(':attribute', 'rendered HTML', $violation)), LiquidException::UNSAFE_HTML);
            }

            return $rendered;
        }

        return $html
            ? $this->message->replaceTemplateVariablesInHtml($content, $data)
            : $this->message->replaceTemplateVariables($content, $data);
    }

    /**
     * True when the HTML that a send renders has a conditional section. The
     * text part of such a message comes from the rendered HTML, because the
     * stored text holds the text of each section for every contact.
     */
    public function hasConditionalSections(): bool
    {
        return ContentConditions::mentions($this->expandedHtml());
    }

    /**
     * The sections of the HTML that a send renders, each valid condition one
     * time, in order. The evaluator reads them.
     *
     * @return list<Section>
     */
    public function conditionSections(): array
    {
        if (! $this->hasConditionalSections()) {
            return [];
        }

        $sections = [];

        foreach (ContentConditions::parse($this->expandedHtml())['sections'] as $section) {
            if ($section['key'] !== null) {
                $sections[$section['key']] ??= $section;
            }
        }

        return array_values($sections);
    }

    /**
     * Count the sections of the HTML that a send renders, and the sections
     * that the condition results of one contact hide. A section is hidden
     * when its condition is false or not valid, or when an outer section is
     * hidden. This is the same rule that compile() uses.
     *
     * @param  array<array-key, mixed>  $conditionResults
     * @return array{hidden: int, total: int}
     */
    public function hiddenSections(array $conditionResults): array
    {
        if (! $this->hasConditionalSections()) {
            return ['hidden' => 0, 'total' => 0];
        }

        $sections = ContentConditions::parse($this->expandedHtml())['sections'];
        $hidden = 0;
        $hiddenUntil = 0;

        foreach ($sections as $section) {
            if ($section['open_start'] < $hiddenUntil || $section['key'] === null || ($conditionResults[$section['key']] ?? false) !== true) {
                $hidden++;
                $hiddenUntil = max($hiddenUntil, (int) $section['close_end']);
            }
        }

        return ['hidden' => $hidden, 'total' => count($sections)];
    }

    /**
     * The parts of the message that a send renders, with the blocks expanded.
     * templateFields() and usesLiquid() both read them, so the instance keeps
     * them and expands the blocks one time.
     *
     * @return list<string>
     */
    private function templateParts(): array
    {
        return $this->templateParts ??= array_values(array_filter([
            $this->compiledHtml(),
            ...array_map(
                fn (?string $part): string => $this->withBlocksExpanded((string) $part),
                [$this->message->text_content, $this->message->subject, $this->message->preview_text],
            ),
        ], fn (string $part): bool => trim($part) !== ''));
    }

    /**
     * The HTML that a send renders, with the blocks expanded. The mailable
     * also expands the blocks before render(), so both compile the same HTML.
     */
    private function expandedHtml(): string
    {
        return once(fn (): string => $this->withBlocksExpanded((string) ($this->message->currentTemplate() ? $this->message->composedHtml() : $this->message->html_content)));
    }

    /**
     * The HTML part with each section compiled. HTML that does not compile
     * has no fields here, because render() throws for each contact.
     */
    private function compiledHtml(): string
    {
        try {
            return $this->compiled[$this->expandedHtml()] ??= ContentConditions::compile($this->expandedHtml());
        } catch (LiquidException) {
            return '';
        }
    }

    /**
     * The send expands the blocks before it replaces the variables, so the
     * variables of a block must be in the template data too.
     */
    private function withBlocksExpanded(string $content): string
    {
        if (! str_contains($content, 'block.') || ! $this->message->client) {
            return $content;
        }

        return $this->message->replaceBlockVariables($content, $this->message->client);
    }
}

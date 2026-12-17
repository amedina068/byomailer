<?php

namespace App\Support;

use App\Models\Message;
use Keepsuit\Liquid\Exceptions\LiquidException;

trait DetectsTemplateVariables
{
    /**
     * Variables handled automatically by the app (URL injection, slot
     * rendering, etc.) and therefore not exposed to the user as editable
     * template variables.
     *
     * @var array<int, string>
     */
    protected array $reservedTemplateVariables = [
        'content',
        'unsubscribe_url',
        'preferences_url',
        'opt_in_url',
        'postal_address',
    ];

    /**
     * Detect the variables of the given content: the {{variable}} placeholders,
     * and for Liquid content each variable that the Liquid code reads. Plain
     * content and content that is not valid Liquid keep the placeholder scan.
     *
     * @return array<int, string>
     */
    public function detectVariables(string $content): array
    {
        if ($content === '') {
            return [];
        }

        return collect($this->liquidVariables($content) ?? $this->placeholderVariables($content))
            ->map(fn (string $match): string => trim($match))
            ->filter()
            ->reject(fn (string $name): bool => in_array($name, $this->reservedTemplateVariables, true))
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * The variables that valid Liquid code reads, without the variables of
     * conditional sections. Null for plain content and invalid Liquid.
     *
     * @return list<string>|null
     */
    private function liquidVariables(string $content): ?array
    {
        if (Liquid::isPlain($content)) {
            return null;
        }

        try {
            $names = Liquid::variables($content);
        } catch (LiquidException) {
            return null;
        }

        return array_values(array_filter(
            $names,
            fn (string $name): bool => ! str_starts_with($name, Message::CONDITION_VARIABLE_PREFIX),
        ));
    }

    /**
     * @return list<string>
     */
    private function placeholderVariables(string $content): array
    {
        preg_match_all('/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/', $content, $matches);

        return $matches[1];
    }
}

<?php

namespace App\Support;

use Closure;

class TemplatePlaceholders
{
    /**
     * Run a transform on content and keep each `{{ variable }}` placeholder
     * as it is.
     *
     * Before the transform, each placeholder becomes a token of letters and
     * digits. After the transform, each token becomes its placeholder again.
     * Markdown cannot read a placeholder as a link destination or as
     * emphasis, and DOMDocument cannot URL-encode its braces in an `href`.
     *
     * @param  Closure(string): string  $transform
     */
    public static function shield(string $content, Closure $transform): string
    {
        $nonce = bin2hex(random_bytes(6));
        $placeholders = [];

        $shielded = (string) preg_replace_callback(
            '/\{\{\{?[^{}]*\}\}\}?/',
            function (array $match) use ($nonce, &$placeholders): string {
                $token = 'byoph'.$nonce.count($placeholders).'x';
                $placeholders[$token] = $match[0];

                return $token;
            },
            $content,
        );

        $result = $transform($shielded);

        return $placeholders === [] ? $result : strtr($result, $placeholders);
    }
}

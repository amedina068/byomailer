<?php

namespace App\Support;

use Closure;

class TemplatePlaceholders
{
    /**
     * Run a transform on content and keep each `{{ variable }}` placeholder
     * and each `{% %}` Liquid tag as it is.
     *
     * Before the transform, each placeholder and each tag becomes a token of
     * letters and digits. After the transform, each token becomes its
     * placeholder or its tag again. Markdown cannot read a token as a link
     * destination or as emphasis, and URL encoding cannot change it.
     *
     * A `<p>` that holds only one tag token loses the `<p>`. A Markdown
     * `{% if %}` on its own line then leaves no empty paragraph in either
     * branch. A placeholder alone in a `<p>` keeps the `<p>`.
     *
     * With `$liquid` false, a `{% %}` tag is only text, as before Liquid. An
     * email that does not use Liquid then renders the same as before.
     *
     * @param  Closure(string): string  $transform
     */
    public static function shield(string $content, Closure $transform, bool $liquid = true): string
    {
        $nonce = bin2hex(random_bytes(6));
        $originals = [];

        $shielded = (string) preg_replace_callback(
            $liquid ? '/\{%.*?%\}|\{\{\{?[^{}]*\}\}\}?/s' : '/\{\{\{?[^{}]*\}\}\}?/',
            function (array $match) use ($nonce, &$originals): string {
                $token = (str_starts_with($match[0], '{%') ? 'byotag' : 'byoph').$nonce.count($originals).'x';
                $originals[$token] = $match[0];

                return $token;
            },
            $content,
        );

        $result = $transform($shielded);

        if ($originals === []) {
            return $result;
        }

        $result = (string) preg_replace('/<p\b[^>]*>(byotag'.$nonce.'\d+x)<\/p>/', '$1', $result);

        return strtr($result, $originals);
    }

    /**
     * Remove the `<p>` around each Liquid tag that is alone in it. The render
     * removes the tag, and an empty paragraph would stay in the email.
     */
    public static function unwrapTags(string $html): string
    {
        return preg_replace('/<p\b[^>]*>\s*(\{%(?:(?!%\}).)*%\})\s*<\/p>/s', '$1', $html) ?? $html;
    }
}

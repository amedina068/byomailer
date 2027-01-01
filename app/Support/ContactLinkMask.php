<?php

namespace App\Support;

/**
 * Hides the uuid of a contact mail in the data that a team member can read.
 *
 * The uuid opens the subscription pages of the contact with no login. A person
 * with the uuid can subscribe the contact again, and only the contact can do
 * that. The links in the sent mails do not change, because the contact needs
 * them at any time after the send.
 */
class ContactLinkMask
{
    public const HIDDEN = '[hidden]';

    private const TAG = 'contact_mail_uuid';

    /**
     * A contact page of `ContactMail`, then the uuid. The slash can have the
     * escape of a URL or of JSON, because a link can be in another URL. The rule
     * for `unsubscribe` also finds `one-click-unsubscribe`.
     */
    private const LINK = '#((?:unsubscribe|resubscribe|preferences|opt-in)(?:\\\\?/|%(?:25)*2F))[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}(?:\?signature=[0-9a-f]+)?#i';

    public static function text(string $text): string
    {
        return (string) preg_replace(self::LINK, '$1'.self::HIDDEN, $text);
    }

    /**
     * Hide the links in each string of the data.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function data(array $data): array
    {
        return array_map(fn (mixed $value): mixed => match (true) {
            is_array($value) => self::data($value),
            is_string($value) => self::text($value),
            default => $value,
        }, $data);
    }

    /**
     * Hide the links, the mail tag and the raw message in an SES payload. The
     * raw message has the links in a MIME encoding, so no part of it stays.
     *
     * @param  array<array-key, mixed>|null  $payload
     * @return array<array-key, mixed>|null
     */
    public static function sesPayload(?array $payload): ?array
    {
        return $payload === null ? null : self::data(self::withoutTagAndRawMessage($payload));
    }

    /**
     * @param  array<array-key, mixed>  $payload
     * @return array<array-key, mixed>
     */
    private static function withoutTagAndRawMessage(array $payload): array
    {
        // A tag or a mail header is a pair, for example `Name` and `Value`.
        foreach (['Name' => 'Value', 'name' => 'value'] as $name => $value) {
            if (is_string($payload[$name] ?? null) && stripos($payload[$name], self::TAG) !== false) {
                $payload[$value] = self::HIDDEN;
            }
        }

        foreach ($payload as $key => $value) {
            if ($key === self::TAG) {
                $payload[$key] = [self::HIDDEN];
            } elseif ($key === 'RawMessage') {
                $payload[$key] = ['Data' => self::HIDDEN];
            } elseif (is_array($value)) {
                $payload[$key] = self::withoutTagAndRawMessage($value);
            }
        }

        return $payload;
    }
}

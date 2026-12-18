<?php

namespace App\Support\Liquid;

use RuntimeException;
use Throwable;

/**
 * A render of Liquid content failed. The message is a fixed text that is
 * safe to store and to show. The engine error is only in `getPrevious()`,
 * because it can hold template code or contact data.
 */
class LiquidException extends RuntimeException
{
    public const UNSAFE_HTML = 'The rendered email contains unsafe HTML. Correct the content and send again.';

    public const SECTION_NOT_CLOSED = 'A conditional section is not closed. Correct the content and send again.';

    public const SECTION_NOT_READABLE = 'The email has a conditional section that BYOMailer cannot read. Correct the content and send again.';

    public const SECTION_OVERLAPS_LIQUID = 'A conditional section and a Liquid tag overlap. Correct the content and send again.';

    public const TOO_MANY_SECTIONS = 'The email has too many conditional sections. Correct the content and send again.';

    /**
     * The part of the message with the error: "subject", "preview text" or
     * "content". It is null when the caller does not know the part.
     */
    public ?string $part = null;

    public function __construct(public readonly ?int $lineNumber, Throwable $previous, ?string $message = null)
    {
        parent::__construct(
            $message ?? ($lineNumber === null
                ? 'Liquid error. Correct the content and send again.'
                : "Liquid error on line {$lineNumber}. Correct the content and send again."),
            previous: $previous,
        );
    }
}

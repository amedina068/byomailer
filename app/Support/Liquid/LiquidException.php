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
    public function __construct(public readonly ?int $lineNumber, Throwable $previous)
    {
        parent::__construct(
            $lineNumber === null
                ? 'Liquid error. Correct the content and send again.'
                : "Liquid error on line {$lineNumber}. Correct the content and send again.",
            previous: $previous,
        );
    }
}

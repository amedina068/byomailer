<?php

namespace App\Support;

use Aws\Exception\AwsException;
use Illuminate\Support\Str;
use Throwable;

/**
 * SES throttling is not a mail failure. The newsletter chunks and the
 * sequence mails use this one check, so both keep the mail pending.
 */
final class SesThrottle
{
    public static function isSesThrottle(Throwable $e): bool
    {
        if ($e instanceof AwsException && $e->getAwsErrorCode() === 'Throttling') {
            return true;
        }

        return Str::contains($e->getMessage(), 'Maximum sending rate exceeded');
    }
}

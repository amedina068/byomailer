<?php

namespace App\Support;

use Aws\Exception\AwsException;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Throwable;

/**
 * Some send errors refuse one address only: an address that is not valid,
 * or an address that SES does not accept. Such an error is not an outage,
 * so the newsletter chunk fails only that mail and sends the next mails.
 *
 * SES also uses `MessageRejected` when an identity is not verified or the
 * account cannot send. These errors stop each mail, so they count as an
 * outage.
 */
final class SesRecipientRejection
{
    private const AWS_ERROR_CODES = ['MessageRejected', 'InvalidParameterValue'];

    private const ACCOUNT_LEVEL_TEXTS = ['not verified', 'suspended', 'paused'];

    public static function isRecipientRejection(Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof RfcComplianceException) {
                return true;
            }

            if ($cause instanceof AwsException) {
                return in_array($cause->getAwsErrorCode(), self::AWS_ERROR_CODES, true)
                    && ! Str::contains((string) $cause->getAwsErrorMessage(), self::ACCOUNT_LEVEL_TEXTS, ignoreCase: true);
            }
        }

        return false;
    }
}

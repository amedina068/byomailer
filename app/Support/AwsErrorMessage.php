<?php

namespace App\Support;

use Aws\Exception\AwsException;
use Illuminate\Support\Facades\Log;

/**
 * Give the AWS error text that a user can see.
 *
 * When AWS answers, its error message is shown. When the request gets no AWS
 * answer, for example on a connection error, the SDK message quotes the AWS
 * endpoint URL. That text goes to the log, and the user gets a fixed message.
 */
class AwsErrorMessage
{
    public const NO_RESPONSE = 'The request to AWS failed before AWS answered. Try again in a few minutes.';

    public static function for(AwsException $exception): string
    {
        $message = $exception->getAwsErrorMessage();

        if (is_string($message) && trim($message) !== '') {
            return $message;
        }

        Log::warning('An AWS request failed with no AWS error message.', [
            'command' => $exception->getCommand()->getName(),
            'error' => $exception->getMessage(),
        ]);

        return self::NO_RESPONSE;
    }
}

<?php

namespace App\Enums;

/**
 * The result of one send_email step of a visual automation for one contact.
 */
enum EmailStepOutcome: string
{
    /** SES accepted the email, now or in an earlier run of the step. */
    case Sent = 'sent';

    /** The email failed. The mail row has a fixed failure reason. */
    case Failed = 'failed';

    /** The node has no usable email: no record, no message or no sender. */
    case Missing = 'missing';

    /** A temporary problem stopped the send. The step tries again later. */
    case Retry = 'retry';
}

<?php

namespace App\Services;

use App\Enums\EmailStepOutcome;
use App\Mail\NewsletterMail;
use App\Models\Contact;
use App\Models\ContactMail;
use App\Models\Message;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Models\VisualAutomationContactStep;
use App\Models\VisualAutomationEmail;
use Aws\Exception\AwsException;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * Sends the email of a send_email node to one contact of a visual automation.
 *
 * The mail row has the contact step as its mailable. The unique index on
 * (contact_id, mailable_type, mailable_id) then allows one mail for each
 * enrollment and node, so a step that runs again finds its row and does not
 * send a second email. A contact that enters the automation again has a new
 * enrollment and new steps, so it gets the email again.
 *
 * The send uses the sequence rules: the sending gate, the suppression list,
 * the unsubscribe and sunset checks and the SES permission. A refused or
 * failed email gets a fixed failure reason. A temporary SES problem leaves
 * the row pending, and the step tries again later.
 */
class VisualAutomationEmailSender
{
    public const BLACKLISTED = 'blacklisted';

    public const UNSUBSCRIBED = 'unsubscribed';

    public const SUNSET = 'sunset';

    /** SES refused the message, for example an address that is not verified. */
    public const MESSAGE_REJECTED = 'message_rejected';

    /** An earlier run reserved the row and stopped during the send. */
    public const SEND_INTERRUPTED = 'send_interrupted';

    public const SEND_FAILED = 'send_failed';

    /**
     * The SES error codes of a temporary problem. The step tries again later.
     */
    private const TEMPORARY_AWS_CODES = ['Throttling', 'ServiceUnavailable', 'InternalFailure', 'RequestTimeout', 'TooManyRequestsException'];

    private const RATE_LIMIT_KEY = 'visual-automation-email:';

    public function __construct(
        private readonly EmailSendingGate $gate,
        private readonly ContactFilterService $contactFilterService,
        private readonly SesPermissionChecker $permissionChecker,
        private readonly UserMailerFactory $userMailerFactory,
        private readonly SesClientManager $sesClients,
    ) {}

    /**
     * @param  array<string, mixed>  $node
     */
    public function send(VisualAutomationContactStep $step, VisualAutomation $automation, Contact $contact, array $node): EmailStepOutcome
    {
        $message = $this->emailOf($automation, $node)?->message;

        if (! $message?->emailIdentity) {
            return EmailStepOutcome::Missing;
        }

        $mail = $this->mailFor($step, $contact, $message);

        if ($mail->status !== 'pending' || $mail->sent_at !== null) {
            return $mail->status === 'failed' ? EmailStepOutcome::Failed : EmailStepOutcome::Sent;
        }

        $user = User::query()->find($automation->user_id);
        $refusal = $user === null ? EmailSendingGate::USER_DEACTIVATED_REASON : $this->refusal($user, $contact);

        if ($refusal !== null) {
            return $this->fail($mail, $refusal);
        }

        if (! $this->takeSendSlot($user)) {
            return EmailStepOutcome::Retry;
        }

        if (! $this->reserve($mail)) {
            return $this->fail($mail, self::SEND_INTERRUPTED);
        }

        return $this->deliver($mail, $message, $contact, $user);
    }

    /**
     * The email of the node. It must belong to the automation, to the node
     * and to the client of the automation.
     *
     * @param  array<string, mixed>  $node
     */
    private function emailOf(VisualAutomation $automation, array $node): ?VisualAutomationEmail
    {
        $emailId = $node['data']['value'] ?? null;

        if (! is_numeric($emailId)) {
            return null;
        }

        return VisualAutomationEmail::withoutGlobalScopes()
            ->with(['message' => fn ($query) => $query->withoutGlobalScopes()->with(['emailIdentity' => fn ($identity) => $identity->withoutGlobalScopes()])])
            ->where('client_id', $automation->client_id)
            ->where('visual_automation_id', $automation->id)
            ->where('node_id', (string) ($node['id'] ?? ''))
            ->find((int) $emailId);
    }

    /**
     * The mail row of this step, made on the first run of the step.
     */
    private function mailFor(VisualAutomationContactStep $step, Contact $contact, Message $message): ContactMail
    {
        return ContactMail::withoutGlobalScopes()->firstOrCreate(
            [
                'contact_id' => $contact->id,
                'mailable_type' => VisualAutomationContactStep::class,
                'mailable_id' => $step->id,
            ],
            [
                'uuid' => (string) Str::uuid(),
                'client_id' => $contact->client_id,
                'message_id' => $message->id,
                'subject' => $message->subject,
                'from_email' => $message->emailIdentity->email,
                'from_name' => $message->from_name ?: $message->emailIdentity->name,
                'scheduled_at' => now(),
                'status' => 'pending',
            ],
        );
    }

    /**
     * The fixed reason that stops the send, or null when the email can go.
     */
    private function refusal(User $user, Contact $contact): ?string
    {
        $decision = $this->gate->evaluate($user);

        return match (true) {
            ! $decision->allowed => $decision->reason ?? EmailSendingGate::SES_SENDING_DISABLED_REASON,
            $this->contactFilterService->isBlacklisted($contact->email, $contact->client_id) => self::BLACKLISTED,
            $contact->unsubscribed_at !== null || $contact->hasUnsubscribedCopy() => self::UNSUBSCRIBED,
            $contact->sunset_at !== null => self::SUNSET,
            ! $this->permissionChecker->hasAll($user, SesPermissionChecker::SEND_EMAIL) => SesPermissionChecker::FAILURE_REASON,
            default => null,
        };
    }

    /**
     * Keep the automation emails of one user under the SES max send rate.
     */
    private function takeSendSlot(User $user): bool
    {
        $perSecond = max(1, $this->sesClients->getMaxSendRateFor($user));

        return RateLimiter::attempt(self::RATE_LIMIT_KEY.$user->id, $perSecond, fn (): bool => true, 1);
    }

    /**
     * Mark the row as in progress before the SES call. If the worker stops
     * during the call, the row keeps the mark. The next run then does not
     * send again, because SES can have accepted the first email.
     */
    private function reserve(ContactMail $mail): bool
    {
        $reservedAt = now();

        $reserved = ContactMail::withoutGlobalScopes()
            ->whereKey($mail->id)
            ->where('status', 'pending')
            ->whereNull('reserved_at')
            ->update(['reserved_at' => $reservedAt]);

        $mail->forceFill(['reserved_at' => $reservedAt])->syncOriginalAttribute('reserved_at');

        return $reserved === 1;
    }

    private function deliver(ContactMail $mail, Message $message, Contact $contact, User $user): EmailStepOutcome
    {
        try {
            $this->fillSendData($mail, $message, $contact);

            $this->userMailerFactory->mailerFor($user)
                ->to(new Address($contact->email, $contact->name))
                ->send(new NewsletterMail($mail));
        } catch (Throwable $exception) {
            return $this->handleSendError($mail, $exception);
        }

        $mail->forceFill([
            'status' => 'sent',
            'sent_at' => now(),
            'reserved_at' => null,
        ])->save();

        return EmailStepOutcome::Sent;
    }

    private function fillSendData(ContactMail $mail, Message $message, Contact $contact): void
    {
        $mail->forceFill([
            'subject' => $message->subject,
            'from_email' => $message->emailIdentity->email,
            'from_name' => $message->from_name ?: $message->emailIdentity->name,
            'template_data' => $message->resolveTemplateData($contact, $mail, [], $message->globalAttributeDefaults($contact->client_id)),
        ])->save();

        $mail->setRelation('message', $message)->setRelation('contact', $contact);
    }

    /**
     * A temporary problem releases the row, so the next run sends it. Any
     * other error fails the row with a fixed reason. The log has the detail,
     * because the exception text can quote contact data.
     */
    private function handleSendError(ContactMail $mail, Throwable $exception): EmailStepOutcome
    {
        $reason = $this->classify($exception);

        Log::warning('A visual automation email was not sent.', [
            'contact_mail_id' => $mail->id,
            'reason' => $reason ?? 'temporary',
            'error' => $exception->getMessage(),
        ]);

        if ($reason === null) {
            $mail->forceFill(['reserved_at' => null])->save();

            return EmailStepOutcome::Retry;
        }

        return $this->fail($mail, $reason);
    }

    /**
     * The fixed failure reason of an error, or null for a temporary problem.
     */
    private function classify(Throwable $exception): ?string
    {
        $aws = $this->awsException($exception);

        if ($aws === null) {
            return $exception instanceof TransportExceptionInterface ? null : self::SEND_FAILED;
        }

        $isTemporary = in_array($aws->getAwsErrorCode(), self::TEMPORARY_AWS_CODES, true)
            || $aws->isConnectionError()
            || (int) $aws->getStatusCode() >= 500
            || Str::contains($aws->getMessage(), 'Maximum sending rate exceeded');

        return match (true) {
            $isTemporary => null,
            $aws->getAwsErrorCode() === 'MessageRejected' => self::MESSAGE_REJECTED,
            default => self::SEND_FAILED,
        };
    }

    /**
     * The SES transport wraps the AWS error in a mailer exception.
     */
    private function awsException(Throwable $exception): ?AwsException
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof AwsException) {
                return $current;
            }
        }

        return null;
    }

    private function fail(ContactMail $mail, string $reason): EmailStepOutcome
    {
        $mail->forceFill([
            'status' => 'failed',
            'failure_reason' => $reason,
            'reserved_at' => null,
        ])->save();

        return EmailStepOutcome::Failed;
    }
}

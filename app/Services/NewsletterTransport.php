<?php

namespace App\Services;

use App\Mail\NewsletterMail;
use App\Models\Contact;
use App\Models\ContactMail;
use App\Models\Message;
use App\Models\Newsletter;
use App\Models\User;
use App\Support\ContactLinkMask;
use App\Support\Liquid\LiquidException;
use App\Support\SesRecipientRejection;
use App\Support\SesThrottle;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

class NewsletterTransport
{
    private const DEFAULT_CHUNK_SIZE = 50;

    private const MAX_FAILURES_IN_A_ROW = 3;

    public function __construct(
        private SesBulkEmailService $bulkEmailService,
        private SesClientManager $clientManager,
        private UserMailerFactory $userMailerFactory,
    ) {}

    public function createTemplate(Newsletter $newsletter, User $owner, Message $message): ?string
    {
        if ($message->currentTemplate()) {
            $message->forceFill([
                'html_content' => $message->composedHtml(),
                'text_content' => $message->composedText(),
            ])->save();
        }

        if (! $this->usesBulkTemplate($message)) {
            return null;
        }

        return $this->bulkEmailService->createNewsletterTemplate($newsletter, $owner, $message);
    }

    public function deleteTemplate(?string $templateName, User $owner): void
    {
        if (! $this->usesSesApi() || $templateName === null) {
            return;
        }

        $this->bulkEmailService->deleteTemplate($templateName, $owner);
    }

    /**
     * @param  Collection<int, Contact>  $contacts
     * @param  Collection<int, ContactMail>  $contactMails
     * @param  array<string, string>  $defaultTemplateData
     */
    public function sendBatch(
        ?string $templateName,
        string $fromEmail,
        ?string $fromName,
        Collection $contacts,
        Collection $contactMails,
        User $user,
        array $defaultTemplateData,
        ?string $tenantName,
        Message $message,
    ): void {
        if ($this->usesBulkTemplate($message)) {
            $this->sendViaSes($templateName, $fromEmail, $fromName, $contacts, $contactMails, $user, $defaultTemplateData, $tenantName, $message);
        } else {
            $this->sendViaMailer($contacts, $contactMails, $user);
        }
    }

    public function getChunkSize(User $user): int
    {
        if (! $this->usesSesApi()) {
            return self::DEFAULT_CHUNK_SIZE;
        }

        $maxSendRate = max(1, $this->clientManager->getMaxSendRateFor($user));
        $jobsPerSecond = max(1, (int) ceil($maxSendRate / self::DEFAULT_CHUNK_SIZE));

        return max(1, (int) floor($maxSendRate / $jobsPerSecond));
    }

    public function usesSesApi(): bool
    {
        return (bool) config('mail.use_ses_api');
    }

    /**
     * SES renders a bulk template with its own `{{ }}` engine, which knows no
     * Liquid. A message with Liquid code renders in BYOMailer and sends one
     * email for each contact, the same way as a sequence step.
     */
    private function usesBulkTemplate(Message $message): bool
    {
        return $this->usesSesApi() && ! $message->usesLiquid();
    }

    /**
     * @param  Collection<int, Contact>  $contacts
     * @param  Collection<int, ContactMail>  $contactMails
     * @param  array<string, string>  $defaultTemplateData
     */
    private function sendViaSes(
        ?string $templateName,
        string $fromEmail,
        ?string $fromName,
        Collection $contacts,
        Collection $contactMails,
        User $user,
        array $defaultTemplateData,
        ?string $tenantName,
        Message $message,
    ): void {
        $message->loadMissing('emailIdentity');

        $destinations = $contacts->map(function (Contact $contact) use ($contactMails, $message) {
            $contactMail = $contactMails->firstWhere('contact_id', $contact->id);
            $contactMail->setRelation('message', $message);

            return [
                'email' => $contact->email,
                'name' => $contact->name,
                'data' => $contactMail->template_data ?? [],
                'tags' => [
                    ['Name' => 'contact_mail_uuid', 'Value' => (string) $contactMail->uuid],
                ],
                'unsubscribe_url' => $contactMail->unsubscribe_link,
                'one_click_unsubscribe_url' => $contactMail->one_click_unsubscribe_link,
            ];
        })->all();

        $results = $this->bulkEmailService->sendBulkTemplatedEmail(
            $templateName,
            $fromEmail,
            $fromName,
            $destinations,
            $user,
            $defaultTemplateData,
            $tenantName,
            $message,
        );

        $this->processResults($results, $contactMails, $destinations);
    }

    /**
     * Send one email for each contact. A failure of one contact marks only
     * its row failed, so bad contact data or one bad address does not stop
     * the chunk. report() runs one time for each exception class.
     *
     * An SES throttle stops the chunk at once. Three transport or account
     * failures in a row are an outage, so the chunk stops too. In both
     * cases this mail and the next mails stay pending. A Liquid failure or
     * a refused address is not an outage.
     *
     * @param  Collection<int, Contact>  $contacts
     * @param  Collection<int, ContactMail>  $contactMails
     */
    private function sendViaMailer(Collection $contacts, Collection $contactMails, User $user): void
    {
        $contactMailsByContact = $contactMails->keyBy('contact_id');
        $failuresInARow = 0;
        $reportedClasses = [];

        foreach ($contacts as $contact) {
            $contactMail = $contactMailsByContact[$contact->id];

            try {
                $this->userMailerFactory->mailerFor($user)
                    ->to($contact->email)
                    ->send(new NewsletterMail($contactMail));
            } catch (Throwable $exception) {
                $isOutage = ! $exception instanceof LiquidException && ! SesRecipientRejection::isRecipientRejection($exception);
                $failuresInARow = $isOutage ? $failuresInARow + 1 : 0;

                if (SesThrottle::isSesThrottle($exception) || $failuresInARow >= self::MAX_FAILURES_IN_A_ROW) {
                    throw $exception;
                }

                $this->markFailed($contactMail, $exception);

                if (! isset($reportedClasses[$exception::class])) {
                    $reportedClasses[$exception::class] = true;
                    report($exception);
                }

                continue;
            }

            $failuresInARow = 0;

            $contactMail->update([
                'status' => 'sent',
                'sent_at' => now(),
            ]);
        }
    }

    /**
     * The engine text and the transport text can quote contact data, so the
     * row gets a fixed text. The log keeps the transport text for support.
     * The engine text of a Liquid error goes only to report().
     */
    private function markFailed(ContactMail $contactMail, Throwable $exception): void
    {
        $contactMail->forceFill([
            'status' => 'failed',
            'failure_reason' => self::failureReason($exception),
        ])->save();

        Log::warning('Newsletter mail failed', [
            'contact_mail_id' => $contactMail->id,
            'error' => $exception->getMessage(),
        ]);
    }

    /**
     * The fixed text that a failed row stores. A Liquid error has its own
     * fixed text. Each other error gets the short name of its class.
     */
    public static function failureReason(Throwable $exception): string
    {
        return $exception instanceof LiquidException
            ? $exception->getMessage()
            : 'The email could not be sent ('.class_basename($exception).'). See the log.';
    }

    /**
     * SES sends the `Send` event later. Until then, `sent_at` is the only
     * record that SES accepted a mail, so a retry of the chunk skips it.
     *
     * @param  array<int, array{Status: string, Error?: string, MessageId?: string}>  $results
     * @param  Collection<int, ContactMail>  $contactMails
     * @param  array<int, array<string, mixed>>  $destinations
     */
    private function processResults(array $results, Collection $contactMails, array $destinations): void
    {
        $acceptedUuids = [];

        foreach ($results as $index => $result) {
            $status = $result['Status'] ?? '';

            if ($status === 'SUCCESS') {
                $acceptedUuids[] = $destinations[$index]['tags'][0]['Value'] ?? null;

                continue;
            }

            $contactMail = $contactMails->firstWhere('uuid', $destinations[$index]['tags'][0]['Value'] ?? null);

            if (! $contactMail) {
                continue;
            }

            $contactMail->forceFill([
                'status' => 'failed',
                'failure_reason' => $result['Error'] ?? $status,
            ])->save();

            Log::warning('SES rejected bulk email entry', [
                'contact_mail_id' => $contactMail->id,
                'status' => $status,
                'error' => $result['Error'] ?? null,
                'template_data' => ContactLinkMask::data($destinations[$index]['data'] ?? []),
            ]);
        }

        ContactMail::query()
            ->whereIn('uuid', array_filter($acceptedUuids))
            ->where('status', 'pending')
            ->update(['status' => 'sent', 'sent_at' => now()]);
    }
}

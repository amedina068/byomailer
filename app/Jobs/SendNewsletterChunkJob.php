<?php

namespace App\Jobs;

use App\Models\Contact;
use App\Models\ContactMail;
use App\Models\Message;
use App\Models\Newsletter;
use App\Models\User;
use App\Services\ContentConditionEvaluator;
use App\Services\NewsletterTransport;
use App\Support\Liquid;
use App\Support\SesSendingLimit;
use App\Support\SesThrottle;
use App\Support\Tenant;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class SendNewsletterChunkJob implements ShouldQueue
{
    use Batchable;
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * The `ses-sending` limiter releases a chunk until a send slot is free.
     * Each release counts as an attempt, so the chunk has no attempt limit.
     * The first real exception fails the chunk.
     */
    public int $tries = 0;

    public int $maxExceptions = 1;

    private const THROTTLE_RELEASE_SECONDS = 5;

    /**
     * @param  array<int, int>  $contactIds
     */
    public function __construct(
        public Newsletter $newsletter,
        public User $user,
        public string $fromEmail,
        public ?string $fromName,
        public array $contactIds,
        public ?string $templateName,
        public Message $message,
        public ?string $tenantName,
    ) {
        $this->onQueue('newsletter');
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [SesSendingLimit::middleware()];
    }

    public function handle(NewsletterTransport $transport, ContentConditionEvaluator $evaluator = new ContentConditionEvaluator): void
    {
        Tenant::run($this->newsletter->client_id, fn () => $this->sendChunk($transport, $evaluator));
    }

    /**
     * One message, client and block map serve each mail of the chunk, so a
     * mail reads no row and the message parses its Liquid one time. The
     * conditional sections are evaluated one time for the whole chunk.
     */
    private function sendChunk(NewsletterTransport $transport, ContentConditionEvaluator $evaluator): void
    {
        if ($this->batch()?->cancelled()) {
            return;
        }

        // The owner of the instance can deactivate the author while the chunks
        // of a large newsletter wait in the queue. Such a chunk sends nothing.
        if ($this->authorIsDeactivated()) {
            Log::warning('SendNewsletterChunkJob skipped: the author is deactivated', [
                'newsletter_id' => $this->newsletter->id,
                'user_id' => $this->user->id,
            ]);

            return;
        }

        // The contact can unsubscribe, be sunset or be blacklisted while the
        // chunk waits in the queue. Check the send rules again before sending.
        $contacts = Contact::withoutGlobalScopes()
            ->whereIn('id', $this->contactIds)
            ->sendable($this->newsletter->client_id)
            ->orderBy('id')
            ->get()
            ->keyBy('id');

        if ($contacts->isEmpty()) {
            return;
        }

        $this->message->loadMissing(['emailIdentity', 'client.blocks' => fn (HasMany $blocks) => $blocks->withoutGlobalScopes()]);

        $contentVariableDefaults = $this->newsletter->content_variables ?? [];
        $globalAttributeDefaults = $this->message->globalAttributeDefaults($this->newsletter->client_id);
        $conditionResults = $evaluator->forContacts($this->message, $contacts);

        ContactMail::insertOrIgnore($contacts->map(
            fn (Contact $contact): array => $this->pendingContactMail($contact, $contentVariableDefaults, $globalAttributeDefaults, $conditionResults[$contact->id] ?? null)->getAttributes(),
        )->values()->all());

        $contactMails = $this->unsentContactMails($contacts->keys()->all());

        if ($contactMails->isEmpty()) {
            return;
        }

        foreach ($contactMails as $contactMail) {
            $contactMail->setRelation('message', $this->message)
                ->setRelation('client', $this->message->client)
                ->setRelation('contact', $contacts[$contactMail->contact_id])
                ->setRelation('mailable', $this->newsletter);

            $results = $conditionResults[$contactMail->contact_id] ?? null;

            if ($contactMail->template_data === null || $contactMail->template_data === []) {
                $contactMail->forceFill([
                    'template_data' => $this->templateData($contacts[$contactMail->contact_id], $contactMail, $contentVariableDefaults, $globalAttributeDefaults, $results),
                ])->save();
            } elseif ($results !== null && ! self::sameResults($contactMail->template_data[Liquid::CONDITION_VARIABLE_PREFIX] ?? null, $results)) {
                // A retry sends an unsent row with the results of now.
                $contactMail->forceFill([
                    'template_data' => [...$contactMail->template_data, Liquid::CONDITION_VARIABLE_PREFIX => $results],
                ])->save();
            }
        }

        $this->sendOrRelease($transport, $contacts->only($contactMails->pluck('contact_id')->all())->values(), $contactMails, $contentVariableDefaults);
    }

    /**
     * MySQL changes the key order of a JSON object, so the compare sorts
     * the keys first. The compare stays strict, so a stored "0" is not the
     * result false.
     *
     * @param  array<string, bool>  $results
     */
    private static function sameResults(mixed $stored, array $results): bool
    {
        if (! is_array($stored)) {
            return false;
        }

        ksort($stored);
        ksort($results);

        return $stored === $results;
    }

    /**
     * SES throttling is not a failure. The job goes back to the queue after
     * a short delay, and the retry skips the mails that have `sent_at`.
     *
     * @param  Collection<int, Contact>  $contacts
     * @param  EloquentCollection<int, ContactMail>  $contactMails
     * @param  array<string, string|null>  $contentVariableDefaults
     */
    private function sendOrRelease(NewsletterTransport $transport, Collection $contacts, EloquentCollection $contactMails, array $contentVariableDefaults): void
    {
        try {
            $transport->sendBatch(
                $this->templateName,
                $this->fromEmail,
                $this->fromName,
                $contacts,
                $contactMails,
                $this->user,
                $contentVariableDefaults,
                $this->tenantName,
                $this->message,
            );
        } catch (Throwable $exception) {
            if (! SesThrottle::isSesThrottle($exception)) {
                throw $exception;
            }

            $this->release(self::THROTTLE_RELEASE_SECONDS);
        }
    }

    private function authorIsDeactivated(): bool
    {
        return User::query()->whereKey($this->user->id)->whereNotNull('deactivated_at')->exists();
    }

    /**
     * The exception text can quote contact data or transport data, so the
     * rows get a fixed text. The log keeps the full text with the ids.
     */
    public function failed(?Throwable $exception): void
    {
        Log::error('SendNewsletterChunkJob failed', [
            'newsletter_id' => $this->newsletter->id,
            'contact_ids' => $this->contactIds,
            'exception' => $exception ? $exception::class : null,
            'error' => $exception?->getMessage(),
        ]);

        ContactMail::query()
            ->where('mailable_type', Newsletter::class)
            ->where('mailable_id', $this->newsletter->id)
            ->whereIn('contact_id', $this->contactIds)
            ->where('status', 'pending')
            ->update([
                'status' => 'failed',
                'failure_reason' => $exception ? NewsletterTransport::failureReason($exception) : 'Chunk job failed',
            ]);
    }

    /**
     * Build the row in memory, so the chunk writes all its rows with one insert.
     *
     * @param  array<string, string|null>  $contentVariableDefaults
     * @param  array<string, string>  $globalAttributeDefaults
     * @param  array<string, bool>|null  $conditionResults
     */
    private function pendingContactMail(Contact $contact, array $contentVariableDefaults, array $globalAttributeDefaults, ?array $conditionResults): ContactMail
    {
        $contactMail = new ContactMail([
            'uuid' => (string) Str::uuid(),
            'client_id' => $this->newsletter->client_id,
            'contact_id' => $contact->id,
            'mailable_type' => Newsletter::class,
            'mailable_id' => $this->newsletter->id,
            'message_id' => $this->message->id,
            'subject' => $this->message->subject,
            'from_email' => $this->fromEmail,
            'from_name' => $this->fromName,
            'scheduled_at' => now(),
            'status' => 'pending',
        ]);
        $contactMail->setRelation('message', $this->message);
        $contactMail->forceFill([
            'template_data' => $this->templateData($contact, $contactMail, $contentVariableDefaults, $globalAttributeDefaults, $conditionResults),
        ])->updateTimestamps();

        return $contactMail;
    }

    /**
     * @param  array<string, string|null>  $contentVariableDefaults
     * @param  array<string, string>  $globalAttributeDefaults
     * @param  array<string, bool>|null  $conditionResults
     * @return array<string, string|array<mixed>|null>
     */
    private function templateData(Contact $contact, ContactMail $contactMail, array $contentVariableDefaults, array $globalAttributeDefaults, ?array $conditionResults): array
    {
        $templateData = $this->message->resolveTemplateData($contact, $contactMail, $contentVariableDefaults, $globalAttributeDefaults, $conditionResults);
        $templateData['unsubscribe_url'] = $contactMail->unsubscribe_link;
        $templateData['preferences_url'] = $contactMail->preferences_link;

        return $templateData;
    }

    /**
     * The rows of this chunk that SES did not accept yet. A worker can die
     * after the insert and before the send, so a retry finds `pending` rows.
     * SES acceptance sets `sent_at`, so those rows are not sent again.
     *
     * @param  array<int, int>  $contactIds
     * @return EloquentCollection<int, ContactMail>
     */
    private function unsentContactMails(array $contactIds): EloquentCollection
    {
        return ContactMail::query()
            ->where('mailable_type', Newsletter::class)
            ->where('mailable_id', $this->newsletter->id)
            ->whereIn('contact_id', $contactIds)
            ->where('status', 'pending')
            ->whereNull('sent_at')
            ->orderBy('id')
            ->get();
    }
}

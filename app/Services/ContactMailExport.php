<?php

namespace App\Services;

use App\Models\Client;
use App\Models\ContactMail;
use App\Models\Message;
use App\Support\ContactLinkMask;
use App\Support\ContentConditions;
use App\Support\HtmlToText;
use App\Support\Liquid\LiquidException;
use App\Support\ReplacesBlockVariables;
use App\Support\SpreadsheetCell;
use Carbon\CarbonInterface;

/**
 * Builds one CSV row per campaign recipient: delivery status, recipient
 * info, and the personalized plain-text body.
 *
 * The body follows the same steps as `BuildsFromContactMail::resolveMessageContent`.
 * The block expansion runs one time per message, not one time per row, so a
 * large export does not run a block query for each recipient.
 *
 * Liquid content renders with the stored template data of each row. A
 * conditional section shows only when the stored results of the row
 * (`bm_condition`) say so. The export does not evaluate a condition again,
 * so the output stays the same after a contact changes. A render
 * error does not stop the export: the cell then shows the content without
 * the contact data, or no content when it has a conditional section. The first render error of an export goes to `report()`.
 *
 * The export hides the personal links of the contact, because a team member
 * reads the file.
 */
class ContactMailExport
{
    use ReplacesBlockVariables;

    /**
     * @var array<int, string>
     */
    private array $expandedBodies = [];

    /**
     * @var array<int, string>
     */
    private array $expandedHtml = [];

    /**
     * @var array<string, string>
     */
    private array $expandedSubjects = [];

    /**
     * One instance for each message, so the Liquid branch and the parsed
     * template are kept across the chunks of the export.
     *
     * @var array<int, Message>
     */
    private array $messages = [];

    private bool $reportedRenderError = false;

    public function __construct(
        private ?Message $fallbackMessage,
        private Client $client,
    ) {}

    /**
     * @return list<string>
     */
    public static function columns(): array
    {
        return [
            'email',
            'name',
            'status',
            'variant',
            'subject',
            'from_email',
            'from_name',
            'scheduled_at',
            'sent_at',
            'delivered_at',
            'opened_at',
            'clicked_at',
            'bounced_at',
            'complained_at',
            'rejected_at',
            'unsubscribed_at',
            'failure_reason',
            'body',
        ];
    }

    /**
     * @return list<string>
     */
    public function row(ContactMail $contactMail): array
    {
        $message = $contactMail->message
            ? $this->messages[$contactMail->message->id] ??= $contactMail->message
            : $this->fallbackMessage;
        $templateData = $this->templateData($contactMail, $message?->usesLiquid() ?? false);

        return array_map(fn (string $cell): string => SpreadsheetCell::escapeFormula(ContactLinkMask::text($cell)), [
            (string) $contactMail->contact?->email,
            (string) $contactMail->contact?->name,
            (string) $contactMail->status,
            strtoupper((string) $message?->variant?->value),
            $this->subject($contactMail, $message, $templateData),
            (string) $contactMail->from_email,
            (string) $contactMail->from_name,
            $this->timestamp($contactMail->scheduled_at),
            $this->timestamp($contactMail->sent_at),
            $this->timestamp($contactMail->delivered_at),
            $this->timestamp($contactMail->opened_at),
            $this->timestamp($contactMail->clicked_at),
            $this->timestamp($contactMail->bounced_at),
            $this->timestamp($contactMail->complained_at),
            $this->timestamp($contactMail->rejected_at),
            $this->timestamp($contactMail->unsubscribed_at),
            (string) $contactMail->failure_reason,
            $message ? $this->body($message, $templateData) : '',
        ]);
    }

    /**
     * Stored template data plus the per-recipient links, as `NewsletterMail`
     * builds it. A plain placeholder takes a scalar only, so nested values are
     * dropped. Liquid content keeps them for its loops. The links are hidden
     * before the render, because a Liquid filter can cut a link into parts.
     *
     * @return array<string, mixed>
     */
    private function templateData(ContactMail $contactMail, bool $liquid): array
    {
        $stored = array_filter(
            $contactMail->template_data ?? [],
            fn (mixed $value): bool => $liquid || is_scalar($value) || $value === null,
        );

        $data = [
            ...ContactLinkMask::data($stored),
            'unsubscribe_url' => ContactLinkMask::text($contactMail->unsubscribe_link ?? ''),
            'preferences_url' => ContactLinkMask::text($contactMail->preferences_link ?? ''),
        ];

        return $liquid ? $data : array_map(fn (mixed $value): string => (string) $value, $data);
    }

    /**
     * The plain-text body of the mail. Liquid content without a stored text
     * body renders as HTML first, the same as the send. A message with a
     * conditional section always does, because its stored text holds the
     * text of each section.
     *
     * @param  array<string, mixed>  $templateData
     */
    private function body(Message $message, array $templateData): string
    {
        if (! $message->usesLiquid() || ($message->text_content !== null && ! $message->hasConditionalSections())) {
            return $this->render($message, $this->expandedBody($message), $templateData, html: false);
        }

        $html = $this->expandedHtml[$message->id] ??= $this->replaceBlockVariables((string) $message->html_content, $this->client);

        return HtmlToText::convert($this->render($message, $html, $templateData, html: true));
    }

    /**
     * @param  array<string, mixed>  $templateData
     */
    private function render(Message $message, string $content, array $templateData, bool $html): string
    {
        try {
            return $message->render($content, $templateData, $html);
        } catch (LiquidException $exception) {
            if (! $this->reportedRenderError) {
                $this->reportedRenderError = true;
                report($exception);
            }

            // The raw content of a section shows its text to every row.
            return ContentConditions::mentions($content) ? '' : $content;
        }
    }

    /**
     * @param  array<string, mixed>  $templateData
     */
    private function subject(ContactMail $contactMail, ?Message $message, array $templateData): string
    {
        $subject = (string) ($contactMail->subject ?? $message?->subject);

        $this->expandedSubjects[$subject] ??= $this->replaceBlockVariablesAsText($subject, $this->client);

        return $message
            ? $this->render($message, $this->expandedSubjects[$subject], $templateData, html: false)
            : $this->expandedSubjects[$subject];
    }

    /**
     * The message's plain-text body with blocks expanded and template
     * placeholders left in place.
     */
    private function expandedBody(Message $message): string
    {
        return $this->expandedBodies[$message->id] ??= $message->text_content === null
            ? HtmlToText::convert($this->replaceBlockVariables((string) $message->html_content, $this->client), $message->usesLiquid())
            : $this->replaceBlockVariablesAsText($message->text_content, $this->client, $message->usesLiquid());
    }

    private function timestamp(?CarbonInterface $value): string
    {
        return $value?->toDateTimeString() ?? '';
    }
}

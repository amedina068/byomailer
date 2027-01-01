<?php

namespace App\Models;

use App\Enums\AbVariant;
use App\Models\Concerns\BelongsToClient;
use App\Scopes\ClientScope;
use App\Services\ContentConditionEvaluator;
use App\Support\ContentConditions;
use App\Support\ContentSlot;
use App\Support\HtmlToText;
use App\Support\Liquid;
use App\Support\Liquid\LiquidException;
use App\Support\MessageRenderer;
use App\Support\ReplacesBlockVariables;
use App\Support\ReplacesTemplateVariables;
use Database\Factories\MessageFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * @property int $id
 * @property int $user_id
 * @property int $client_id
 * @property string $subject
 * @property string|null $preview_text
 * @property string $markdown_content
 * @property string $html_content
 * @property string|null $text_content
 * @property string|null $from_email
 * @property string|null $from_name
 * @property int|null $email_identity_id
 * @property int|null $email_template_id
 * @property string|null $template_slot_content
 * @property bool $legacy_placeholders
 * @property AbVariant|null $variant
 * @property string $messageable_type
 * @property int $messageable_id
 * @property EmailIdentity|null $emailIdentity
 *
 * @phpstan-import-type Section from ContentConditions
 */
class Message extends Model
{
    /** @use HasFactory<MessageFactory> */
    use BelongsToClient, HasFactory, ReplacesBlockVariables, ReplacesTemplateVariables;

    /**
     * @var list<string>
     */
    public const RESERVED_TEMPLATE_FIELDS = ['unsubscribe_url', 'preferences_url', 'postal_address'];

    /**
     * @var list<string>
     */
    protected $guarded = [];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'legacy_placeholders' => false,
    ];

    private ?MessageRenderer $renderer = null;

    /**
     * The compile memo of the renderer. See MessageRenderer.
     *
     * @var array<string, string>
     */
    private array $compiled = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'variant' => AbVariant::class,
            'legacy_placeholders' => 'boolean',
        ];
    }

    /**
     * A message from before Liquid keeps the old replacement until an author
     * changes its content. A send and `messages:resync-templates` also write
     * the HTML of a message with a template. That is not a change of an author,
     * so the HTML counts only with no template. Each save makes the text from
     * the HTML again, so the text alone is never a change. An old message keeps
     * its stored text when its HTML stays the same.
     */
    protected static function booted(): void
    {
        static::updating(function (Message $message): void {
            $authorColumns = ['subject', 'preview_text', 'markdown_content', 'template_slot_content', 'email_template_id'];

            if ($message->email_template_id === null) {
                $authorColumns[] = 'html_content';
            }

            if (! $message->legacy_placeholders) {
                return;
            }

            if ($message->isDirty($authorColumns)) {
                $message->legacy_placeholders = false;
            } elseif ($message->email_template_id === null) {
                $message->text_content = $message->getOriginal('text_content');
            }
        });
    }

    /**
     * @return BelongsTo<Client, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<EmailIdentity, $this>
     */
    public function emailIdentity(): BelongsTo
    {
        return $this->belongsTo(EmailIdentity::class);
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function messageable(): MorphTo
    {
        return $this->morphTo();
    }

    public function body(): string
    {
        if ($this->html_content) {
            return (string) $this->html_content;
        }

        if ($this->text_content) {
            return (string) $this->text_content;
        }

        return '';
    }

    /**
     * @return array<int, string>
     */
    public function templateFields(): array
    {
        return $this->renderer()->templateFields();
    }

    /**
     * True when the message renders through Liquid. See MessageRenderer.
     */
    public function usesLiquid(): bool
    {
        return $this->renderer()->usesLiquid();
    }

    /**
     * Render one part of the message with the template data of a contact.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws LiquidException
     */
    public function render(string $content, array $data, bool $html = true): string
    {
        return $this->renderer()->render($content, $data, $html);
    }

    /**
     * True when the HTML that a send renders has a conditional section.
     */
    public function hasConditionalSections(): bool
    {
        return $this->renderer()->hasConditionalSections();
    }

    /**
     * Each valid condition of the HTML that a send renders, one time.
     *
     * @return list<Section>
     */
    public function conditionSections(): array
    {
        return $this->renderer()->conditionSections();
    }

    /**
     * The number of sections that the condition results hide, and the
     * number of sections. See MessageRenderer.
     *
     * @param  array<array-key, mixed>  $conditionResults
     * @return array{hidden: int, total: int}
     */
    public function hiddenSections(array $conditionResults): array
    {
        return $this->renderer()->hiddenSections($conditionResults);
    }

    private function renderer(): MessageRenderer
    {
        return $this->renderer ??= new MessageRenderer($this, $this->compiled);
    }

    /**
     * Liquid content keeps a list attribute as a list, so a `{% for %}` loop
     * can read it. Plain content gets the text of the old replacement.
     *
     * @return array<string, string|array<mixed>|null>
     */
    public function templateData(Contact $contact, ContactMail $contactMail): array
    {
        return collect($this->templateFields())
            ->mapWithKeys(function (string $field) use ($contact, $contactMail): array {
                if ($field === 'unsubscribe_url') {
                    return [$field => $contactMail->unsubscribe_link ?? ''];
                }

                if ($field === 'preferences_url') {
                    return [$field => $contactMail->preferences_link ?? ''];
                }

                if ($field === 'postal_address') {
                    return [$field => $this->postalAddress()];
                }

                return [$field => $this->usesLiquid() ? $contact->getTemplateValue($field) : $contact->getTemplateAttribute($field)];
            })
            ->all();
    }

    /**
     * The send asks for the postal address once for each contact. The message
     * keeps the result, so the client is read one time for each instance.
     */
    private function postalAddress(): string
    {
        return once(fn (): string => (string) Client::query()->whereKey($this->client_id)->value('postal_address'));
    }

    /**
     * Resolve template data with fallback tiers: contact value, then
     * per-newsletter/sequence content variable defaults, then the client's
     * global attribute defaults.
     *
     * A message with a conditional section also gets the condition results
     * of the contact under `bm_condition`. The caller passes the results of
     * a group send, or the message evaluates this one contact. The results
     * are written last, and an author default in that namespace is dropped.
     *
     * @param  array<string, string|null>  $contentVariableDefaults
     * @param  array<string, string>  $globalAttributeDefaults
     * @param  array<string, bool>|null  $conditionResults
     * @return array<string, string|array<mixed>|null>
     */
    public function resolveTemplateData(Contact $contact, ContactMail $contactMail, array $contentVariableDefaults = [], array $globalAttributeDefaults = [], ?array $conditionResults = null): array
    {
        $templateData = $this->templateData($contact, $contactMail);

        foreach ([$contentVariableDefaults, $globalAttributeDefaults] as $defaults) {
            foreach ($defaults as $key => $defaultValue) {
                if (Liquid::isConditionVariable((string) $key)) {
                    continue;
                }

                // An empty default leaves a Liquid variable null, so `{% if %}` reads it as false.
                if ($this->usesLiquid() && ($defaultValue === null || $defaultValue === '')) {
                    continue;
                }

                if (! isset($templateData[$key]) || $templateData[$key] === '') {
                    $templateData[$key] = (string) ($defaultValue ?? '');
                }
            }
        }

        if ($this->hasConditionalSections()) {
            $templateData[Liquid::CONDITION_VARIABLE_PREFIX] = $conditionResults
                ?? (new ContentConditionEvaluator)->forContacts($this, new Collection([$contact]))[$contact->id]
                ?? [];
        }

        return $templateData;
    }

    /**
     * Global attribute defaults for this message's detected variables, keyed
     * by attribute name. Bounded to detected fields so callers never persist
     * unrelated attributes into contact_mails.template_data. Runs in
     * background contexts, so the caller passes the tenant explicitly.
     *
     * @return array<string, string>
     */
    public function globalAttributeDefaults(?int $clientId): array
    {
        if ($clientId === null) {
            return [];
        }

        $fields = collect($this->templateFields())
            ->reject(fn (string $field): bool => in_array($field, self::RESERVED_TEMPLATE_FIELDS, true))
            ->values()
            ->all();

        return ContactAttribute::defaultsForNames($fields, $clientId);
    }

    /**
     * @return BelongsTo<EmailTemplate, $this>
     */
    public function template(): BelongsTo
    {
        return $this->belongsTo(EmailTemplate::class, 'email_template_id');
    }

    /**
     * Resolve the template bound to this message. Safe in background/queue
     * contexts where ClientScope is a no-op — looked up by primary key.
     */
    public function currentTemplate(): ?EmailTemplate
    {
        if (! $this->email_template_id) {
            return null;
        }

        if (! $this->relationLoaded('template')) {
            $template = EmailTemplate::query()
                ->withoutGlobalScope(ClientScope::class)
                ->where(function (Builder $query): void {
                    $query->where('client_id', $this->client_id)->orWhereNull('client_id');
                })
                ->find($this->email_template_id);

            $this->setRelation('template', $template);
        }

        $template = $this->template;

        return $template && ($template->client_id === null || $template->client_id === $this->client_id)
            ? $template
            : null;
    }

    /**
     * Body HTML composed with the template's CURRENT html_content, re-hydrating
     * the live template around the stored slot content so template edits reach
     * not-yet-sent messages at send time. Falls back to the stored html_content
     * when the message is not bound to a template.
     */
    public function composedHtml(): string
    {
        $template = $this->currentTemplate();

        if (! $template || $this->template_slot_content === null) {
            return (string) $this->html_content;
        }

        return ContentSlot::hydrate(
            $template->html_content,
            (string) ($this->template_slot_content ?? ''),
        );
    }

    /**
     * Plain-text body kept in sync with composedHtml(). Recomputed from the
     * current template when one is bound; otherwise the stored text_content.
     */
    public function composedText(): string
    {
        if (! $this->currentTemplate()) {
            return (string) $this->text_content;
        }

        return HtmlToText::convert(ContentSlot::unwrap($this->composedHtml()), ! $this->legacy_placeholders);
    }
}

<?php

namespace App\Services;

use App\Models\Contact;
use App\Models\ContactMail;
use App\Models\Segment;
use App\Models\Sequence;
use App\Models\SequenceStep;
use App\Models\VisualAutomationEnrollment;
use App\Support\ContactAttributeCondition;
use App\Support\VisualAutomationSplit;

/**
 * Evaluates the engagement, attribute, segment and random split conditions
 * of a visual automation. The engine evaluates the tag, list, topic and
 * sequence conditions itself.
 *
 * Each query reads only the records of the client of the contact. A value
 * that the evaluator cannot read gives false, so the contact takes the no
 * branch.
 */
class VisualAutomationConditionEvaluator
{
    public const TYPES = ['opened_email', 'clicked_email', 'attribute', 'in_segment', 'not_in_segment', 'random_split'];

    public const MAX_ENGAGEMENT_DAYS = 365;

    public function __construct(private readonly ContactFilterService $filters) {}

    public function handles(string $conditionType): bool
    {
        return in_array($conditionType, self::TYPES, true);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function evaluate(string $conditionType, Contact $contact, array $data, VisualAutomationEnrollment $enrollment, string $nodeId): bool
    {
        return match ($conditionType) {
            'opened_email' => $this->engagedWithin($contact, 'opened_at', $data),
            'clicked_email' => $this->engagedWithin($contact, 'clicked_at', $data),
            'attribute' => $this->attributeMatches($contact, $data),
            'in_segment' => $this->segmentMatch($contact, $data['value'] ?? null) === true,
            'not_in_segment' => $this->segmentMatch($contact, $data['value'] ?? null) === false,
            'random_split' => VisualAutomationSplit::takesYes($enrollment->id, $nodeId, $data['percent'] ?? null),
            default => false,
        };
    }

    /**
     * Whether the contact opened or clicked a mail in the last `days` days.
     * With a sequence id in `value`, only the mails of that sequence count.
     * The query starts at the mails of one contact, so it uses the
     * (contact_id, mailable_type, mailable_id) index.
     *
     * @param  array<string, mixed>  $data
     */
    private function engagedWithin(Contact $contact, string $column, array $data): bool
    {
        $days = filter_var($data['days'] ?? null, FILTER_VALIDATE_INT);
        $sequenceId = $data['value'] ?? null;

        if (! is_int($days) || $days < 1 || $days > self::MAX_ENGAGEMENT_DAYS || ($sequenceId !== null && ! is_numeric($sequenceId))) {
            return false;
        }

        $mails = ContactMail::withoutGlobalScopes()
            ->where('contact_id', $contact->id)
            ->where('client_id', $contact->client_id)
            ->where($column, '>=', now()->subDays($days));

        if ($sequenceId !== null) {
            $mails->where('mailable_type', SequenceStep::class)
                ->whereIn('mailable_id', SequenceStep::query()
                    ->select('sequence_steps.id')
                    ->whereIn('sequence_id', Sequence::withoutGlobalScopes()
                        ->select('id')
                        ->where('client_id', $contact->client_id)
                        ->whereKey((int) $sequenceId)));
        }

        return $mails->exists();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function attributeMatches(Contact $contact, array $data): bool
    {
        $key = $data['attribute_key'] ?? null;
        $operator = $data['operator'] ?? null;

        if (! is_string($key) || $key === '' || ! is_string($operator)) {
            return false;
        }

        return ContactAttributeCondition::matches($contact->extra_attributes, $key, $operator, $data['attribute_value'] ?? null);
    }

    /**
     * Whether the contact matches the saved segment, or null when the
     * segment is missing, belongs to another client, or has a filter that
     * the app cannot read. Both segment conditions are then false.
     */
    private function segmentMatch(Contact $contact, mixed $segmentId): ?bool
    {
        if (! is_numeric($segmentId)) {
            return null;
        }

        $segment = Segment::withoutGlobalScopes()
            ->where('client_id', $contact->client_id)
            ->find((int) $segmentId);
        $filters = $segment?->getAttribute('filters');

        if (! is_array($filters) || ! $this->filters->canReadFilters($contact->client_id, $filters)) {
            return null;
        }

        $query = Contact::withoutGlobalScopes()
            ->where('client_id', $contact->client_id)
            ->whereKey($contact->id);

        return $this->filters->applyFiltersToQuery($query, $filters)->exists();
    }
}

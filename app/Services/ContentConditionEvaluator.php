<?php

namespace App\Services;

use App\Enums\FilterCategory;
use App\Enums\FilterMode;
use App\Models\Contact;
use App\Models\Message;
use App\Models\Segment;
use App\Support\ConditionReferences;
use App\Support\ContentConditions;
use App\Support\Tenant;
use Illuminate\Support\Collection;
use Throwable;
use WeakMap;

/**
 * Decides which conditional sections of a message each contact sees. The
 * result is contact id => condition key => true or false.
 *
 * Each distinct condition runs one contacts query for all the contacts,
 * through ContactFilterService. The tag, list, topic and segment references
 * load one time for each Message instance, in the client of the message. A
 * message with no section runs no query.
 *
 * The evaluator fails closed. Old blocks skip the save rule, so a condition
 * can name a tag, list or topic that does not exist in the client. Mode
 * "any" ignores such a value. In mode "all" or "none", it makes the filter
 * match nobody. A missing, foreign or archived segment matches nobody. A
 * filter with no usable value and an empty filter list match nobody. A
 * query error hides the section from each contact and does not stop the
 * send.
 *
 * @phpstan-import-type Section from ContentConditions
 */
class ContentConditionEvaluator
{
    /**
     * ContactFilterService reads a filter with an unknown category as "no
     * contact matches".
     */
    private const NOBODY_CATEGORY = 'nobody';

    /**
     * The filters of each condition of a message, by key. Null matches nobody.
     *
     * @var WeakMap<Message, array<string, array<int, array<string, mixed>>|null>>|null
     */
    private static ?WeakMap $conditions = null;

    public function __construct(private ContactFilterService $contactFilters = new ContactFilterService) {}

    /**
     * @param  Collection<array-key, Contact>  $contacts
     * @return array<int, array<string, bool>>
     */
    public function forContacts(Message $message, Collection $contacts): array
    {
        if ($contacts->isEmpty() || ! $message->hasConditionalSections()) {
            return [];
        }

        $ids = $contacts->map(fn (Contact $contact): int => $contact->id)->values()->all();

        // The database requires a client, but a message in memory can have
        // none. Then no reference can be checked, so each section is hidden.
        if ($message->getAttribute('client_id') === null) {
            return array_fill_keys($ids, array_fill_keys(array_column($message->conditionSections(), 'key'), false));
        }

        return Tenant::run($message->client_id, function () use ($message, $ids): array {
            $conditions = $this->conditions($message);
            $results = array_fill_keys($ids, array_fill_keys(array_keys($conditions), false));

            foreach ($conditions as $key => $filters) {
                foreach ($filters === null ? [] : $this->matchingIds($message->client_id, $ids, $filters) as $id) {
                    $results[$id][$key] = true;
                }
            }

            return $results;
        });
    }

    /**
     * @param  list<int>  $ids
     * @param  array<int, array<string, mixed>>  $filters
     * @return list<int>
     */
    private function matchingIds(int $clientId, array $ids, array $filters): array
    {
        try {
            return $this->contactFilters
                ->applyFiltersToQuery(Contact::withoutGlobalScopes()->whereIn('id', $ids)->where('client_id', $clientId), $filters)
                ->orderBy('id')
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->values()
                ->all();
        } catch (Throwable $exception) {
            report($exception);

            return [];
        }
    }

    /**
     * @return array<string, array<int, array<string, mixed>>|null>
     */
    private function conditions(Message $message): array
    {
        self::$conditions ??= new WeakMap;

        return self::$conditions[$message] ??= $this->loadConditions($message);
    }

    /**
     * @return array<string, array<int, array<string, mixed>>|null>
     */
    private function loadConditions(Message $message): array
    {
        $sections = $message->conditionSections();
        $segments = $this->segmentFilters($message->client_id, $sections);

        // The filters of the segments pass the same reference checks as the
        // filters of the sections. One lookup for each label covers both.
        $filterLists = [
            ...array_filter($sections, fn (array $section): bool => ! array_key_exists('segment_id', (array) $section['condition'])),
            ...array_map(fn (array $filters): array => ['number' => 0, 'condition' => $filters], array_values($segments)),
        ];
        $existing = ConditionReferences::existing($message->client_id, ConditionReferences::collect($filterLists));
        $conditions = [];

        foreach ($sections as $section) {
            $condition = (array) $section['condition'];
            $filters = array_key_exists('segment_id', $condition) ? $segments[$condition['segment_id']] ?? null : $condition;
            $filters = $filters === null ? null : array_map(fn (array $filter): array => $this->usable($filter, $existing), $filters);

            // ContactFilterService matches each contact for an empty list.
            $conditions[(string) $section['key']] = $filters === [] ? null : $filters;
        }

        return $conditions;
    }

    /**
     * The filters of each active segment of the client that a section names.
     * One query for all the segments.
     *
     * @param  list<Section>  $sections
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function segmentFilters(int $clientId, array $sections): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn (array $section): mixed => $section['condition']['segment_id'] ?? null, $sections))));

        if ($ids === []) {
            return [];
        }

        return Segment::withoutGlobalScopes()
            ->where('client_id', $clientId)
            ->whereKey($ids)
            ->whereNull('archived_at')
            ->orderBy('id')
            ->get()
            ->mapWithKeys(fn (Segment $segment): array => [$segment->id => $segment->filters])
            ->all();
    }

    /**
     * The filter with only the values that exist in the client, or a filter
     * that matches nobody. Each tag name becomes the stored name, so the
     * filter matches without case on each database engine.
     *
     * @param  array<string, mixed>  $filter
     * @param  array<string, array<string, string>>  $existing
     * @return array<string, mixed>
     */
    private function usable(array $filter, array $existing): array
    {
        $category = FilterCategory::fromStored($filter['category'] ?? null);
        $mode = $category?->storedMode($filter['mode'] ?? null);

        // A date or engagement filter has no mode and no value list.
        if ($mode === null) {
            return $filter;
        }

        $values = (array) ($filter['values'] ?? []);
        $label = ConditionReferences::label($filter['category'] ?? null);
        $usable = match (true) {
            $label !== null => array_filter(array_map(
                fn (string $value): ?string => $existing[$label][ConditionReferences::normalized($label, $value)] ?? null,
                ConditionReferences::values($filter),
            ), fn (?string $value): bool => $value !== null),
            $category === FilterCategory::Location => array_filter($values, fn (mixed $value): bool => is_string($value) && $value !== ''),
            default => array_filter($values, $this->isUsableAttribute(...)),
        };
        $usable = array_values($usable);

        if ($usable === [] || ($mode !== FilterMode::Any && count($usable) !== count($values))) {
            return ['connector' => $filter['connector'] ?? null, 'category' => self::NOBODY_CATEGORY];
        }

        return [...$filter, 'values' => $usable];
    }

    private function isUsableAttribute(mixed $value): bool
    {
        return is_array($value)
            && is_string($value['key'] ?? null)
            && $value['key'] !== ''
            && (! isset($value['value']) || is_scalar($value['value']));
    }
}

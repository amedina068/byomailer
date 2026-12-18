<?php

namespace App\Support;

use App\Models\MailList;
use App\Models\Segment;
use App\Models\Tag;
use App\Models\Topic;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The tags, lists, topics and segments that the conditional sections of an
 * email refer to, and the lookup of those that do not exist in a client.
 * The save rule refuses a missing reference. The send evaluator fails
 * closed on it.
 *
 * A reference is [section number, label, value]. The label is "tag",
 * "list", "topic" or "segment". The value is the tag name or the id as a
 * string.
 *
 * @phpstan-import-type Section from ContentConditions
 *
 * @phpstan-type Reference array{int, string, string}
 */
class ConditionReferences
{
    /** The filter categories with references, and the label of each. */
    private const LABELS = ['tags' => 'tag', 'lists' => 'list', 'topics' => 'topic'];

    /** The model and the column of each label. */
    private const MODELS = [
        'tag' => [Tag::class, 'name'],
        'list' => [MailList::class, 'id'],
        'topic' => [Topic::class, 'id'],
        'segment' => [Segment::class, 'id'],
    ];

    /**
     * The reference label of a filter category, or null for a category
     * without references (attributes).
     */
    public static function label(mixed $category): ?string
    {
        return is_string($category) ? self::LABELS[$category] ?? null : null;
    }

    /**
     * The references of the sections in order. A section with an error has
     * none.
     *
     * @param  list<Section>  $sections
     * @return list<Reference>
     */
    public static function collect(array $sections): array
    {
        $references = [];

        foreach ($sections as $section) {
            $condition = $section['condition'] ?? [];

            if (array_key_exists('segment_id', $condition)) {
                $references[] = [$section['number'], 'segment', (string) $condition['segment_id']];

                continue;
            }

            foreach ($condition as $filter) {
                $label = self::label($filter['category'] ?? null);

                foreach ($label === null ? [] : self::values($filter) as $value) {
                    $references[] = [$section['number'], $label, $value];
                }
            }
        }

        return $references;
    }

    /**
     * The reference values of one filter: each tag name trimmed, each id as
     * a string. A value that is not a scalar is not a reference.
     *
     * @param  array<array-key, mixed>  $filter
     * @return list<string>
     */
    public static function values(array $filter): array
    {
        $tag = self::label($filter['category'] ?? null) === 'tag';
        $values = array_filter((array) ($filter['values'] ?? []), is_scalar(...));

        return array_values(array_map(fn (mixed $value): string => $tag ? trim((string) $value) : (string) (int) $value, $values));
    }

    /**
     * The references whose record does not exist in the client, in order.
     * One query per label, so at most 4 queries.
     *
     * @param  list<Reference>  $references
     * @return list<Reference>
     */
    public static function missing(int $clientId, array $references): array
    {
        $existing = self::existing($clientId, $references);

        return array_values(array_filter($references, fn (array $reference): bool => ! isset($existing[$reference[1]][self::normalized($reference[1], $reference[2])])));
    }

    /**
     * The stored value of each reference that exists in the client, by label
     * and by normalized value. A tag gives the name that the database holds,
     * so a caller can filter by that name. One query per label.
     *
     * Tag names match without case, as the MySQL collation and the contact
     * filters match them. lower() in SQLite changes ASCII letters only, so
     * the query also matches the exact name.
     *
     * @param  list<Reference>  $references
     * @return array<string, array<string, string>>
     */
    public static function existing(int $clientId, array $references): array
    {
        $existing = [];

        foreach (self::MODELS as $label => [$model, $column]) {
            $wanted = array_values(array_unique(array_column(array_filter($references, fn (array $reference): bool => $reference[1] === $label), 2)));
            $query = $model::query()->where('client_id', $clientId)->orderBy('id');

            if ($label === 'tag') {
                $lower = DB::raw('lower('.$query->getQuery()->getGrammar()->wrap($column).')');
                $query->where(fn (Builder $names) => $names->whereIn($column, $wanted)->orWhereIn($lower, array_map(mb_strtolower(...), $wanted)));
            } else {
                $query->whereIn($column, $wanted);
            }

            $existing[$label] = [];

            foreach ($wanted === [] ? [] : $query->pluck($column)->all() as $value) {
                $existing[$label][self::normalized($label, (string) $value)] ??= (string) $value;
            }
        }

        return $existing;
    }

    /**
     * The form in which two references are equal: a tag name in lower case,
     * an id as it is.
     */
    public static function normalized(string $label, string $value): string
    {
        return $label === 'tag' ? mb_strtolower($value) : $value;
    }
}

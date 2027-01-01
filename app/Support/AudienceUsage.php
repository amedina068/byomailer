<?php

namespace App\Support;

use App\Enums\NewsletterStatus;
use App\Models\Automation;
use App\Models\MailList;
use App\Models\Newsletter;
use App\Models\Segment;
use App\Models\Sequence;
use App\Models\SequenceStep;
use App\Models\Tag;
use App\Models\Topic;
use App\Models\VisualAutomation;
use Illuminate\Support\Collection;

/**
 * Finds the items that select contacts by a list or a topic: the filters of
 * newsletters, sequences, sequence steps and segments, and the triggers,
 * conditions and actions of automations, and the goals and exit conditions
 * of visual automations. When the list or the topic goes
 * away, these items select a different audience or fail. Sent newsletters
 * do not count. For a tag, it finds only the automations (ofTag). For a
 * segment, it finds the items that target or read the segment (ofSegment).
 *
 * @phpstan-type UsageItem array{id: int, name: string}
 * @phpstan-type Usage array{newsletters: list<UsageItem>, sequences: list<UsageItem>, segments: list<UsageItem>, automations: list<UsageItem>, visual_automations: list<UsageItem>}
 */
class AudienceUsage
{
    /**
     * The automation trigger, condition and action types that keep the id
     * of a list, a topic or a tag, by filter category.
     *
     * @var array<string, list<string>>
     */
    private const AUTOMATION_TYPES = [
        'lists' => ['contact_added_to_list', 'removed_from_list', 'add_list', 'remove_list', 'in_list', 'not_in_list'],
        'topics' => ['subscribed_to_topic', 'not_subscribed_to_topic'],
        'tags' => ['tag_added', 'removed_tag', 'add_tag', 'remove_tag', 'has_tag', 'not_has_tag'],
        'visual_automations' => ['start_automation'],
        'segments' => ['in_segment', 'not_in_segment'],
    ];

    /**
     * Find the items that use the list or one of its topics. The topics of
     * a list go away with the list.
     *
     * @return Usage
     */
    public static function ofList(MailList $list): array
    {
        return self::find([
            'lists' => [$list->id],
            'topics' => $list->topics()->pluck('id')->all(),
        ]);
    }

    /**
     * Find the items that use the topic.
     *
     * @return Usage
     */
    public static function ofTopic(Topic $topic): array
    {
        return self::find(['topics' => [$topic->id]]);
    }

    /**
     * Find the automations and the visual automations that use the tag. A
     * saved filter keeps the name of a tag, not its id, so TagUsage checks
     * the filters.
     *
     * @return Usage
     */
    public static function ofTag(Tag $tag): array
    {
        return [
            'newsletters' => [],
            'sequences' => [],
            'segments' => [],
            ...self::automationUsage(['tags' => [$tag->id]]),
        ];
    }

    /**
     * Find the other visual automations whose start_automation action
     * enrolls contacts in this automation.
     *
     * @return Usage
     */
    public static function ofVisualAutomation(VisualAutomation $automation): array
    {
        $usage = self::automationUsage(['visual_automations' => [$automation->id]]);

        return [
            'newsletters' => [],
            'sequences' => [],
            'segments' => [],
            'automations' => [],
            'visual_automations' => array_values(array_filter(
                $usage['visual_automations'],
                fn (array $item): bool => $item['id'] !== $automation->id,
            )),
        ];
    }

    /**
     * Find the newsletters and sequences that target the segment, and the
     * visual automations whose conditions read it. Segment filters cannot
     * name a segment, so the segment list stays empty. Sent newsletters do
     * not count.
     *
     * @return Usage
     */
    public static function ofSegment(Segment $segment): array
    {
        $newsletters = Newsletter::query()
            ->where('segment_id', $segment->id)
            ->whereIn('status', NewsletterStatus::unfinished())
            ->orderBy('id')
            ->get(['id', 'title'])
            ->map(fn (Newsletter $newsletter): array => ['id' => $newsletter->id, 'name' => (string) $newsletter->title]);

        $sequences = Sequence::query()
            ->where('segment_id', $segment->id)
            ->orderBy('id')
            ->get(['id', 'name'])
            ->map(fn (Sequence $sequence): array => ['id' => $sequence->id, 'name' => (string) $sequence->name]);

        return [
            'newsletters' => self::items($newsletters),
            'sequences' => self::items($sequences),
            'segments' => [],
            ...self::automationUsage(['segments' => [$segment->id]]),
        ];
    }

    /**
     * @param  Usage  $usage
     */
    public static function isInUse(array $usage): bool
    {
        return collect($usage)->flatten(1)->isNotEmpty();
    }

    /**
     * Name each item, for example `newsletter "Spring sale" (#4)`.
     *
     * @param  Usage  $usage
     */
    public static function describe(array $usage): string
    {
        $labels = [
            'newsletters' => 'newsletter',
            'sequences' => 'sequence',
            'segments' => 'segment',
            'automations' => 'automation',
            'visual_automations' => 'visual automation',
        ];

        return collect($usage)
            ->flatMap(fn (array $items, string $type): array => array_map(
                fn (array $item): string => "{$labels[$type]} \"{$item['name']}\" (#{$item['id']})",
                $items,
            ))
            ->implode(', ');
    }

    /**
     * @param  array<string, list<int>>  $idsByCategory
     * @return Usage
     */
    private static function find(array $idsByCategory): array
    {
        $usesFilters = fn (mixed $filters): bool => self::filtersUse($filters, $idsByCategory);

        $newsletters = Newsletter::query()
            ->whereIn('status', NewsletterStatus::unfinished())
            ->whereNotNull('filters')
            ->orderBy('id')
            ->get(['id', 'title', 'filters'])
            ->filter(fn (Newsletter $newsletter): bool => $usesFilters($newsletter->filters))
            ->map(fn (Newsletter $newsletter): array => ['id' => $newsletter->id, 'name' => (string) $newsletter->title]);

        $stepSequenceIds = SequenceStep::query()
            ->whereIn('sequence_id', Sequence::query()->select('id'))
            ->whereNotNull('filters')
            ->get(['sequence_id', 'filters'])
            ->filter(fn (SequenceStep $step): bool => $usesFilters($step->filters))
            ->pluck('sequence_id');

        $sequences = Sequence::query()
            ->orderBy('id')
            ->get(['id', 'name', 'filters'])
            ->filter(fn (Sequence $sequence): bool => $usesFilters($sequence->filters) || $stepSequenceIds->contains($sequence->id))
            ->map(fn (Sequence $sequence): array => ['id' => $sequence->id, 'name' => (string) $sequence->name]);

        $segments = Segment::query()
            ->orderBy('id')
            ->get(['id', 'name', 'filters'])
            ->filter(fn (Segment $segment): bool => $usesFilters($segment->filters))
            ->map(fn (Segment $segment): array => ['id' => $segment->id, 'name' => (string) $segment->name]);

        return [
            'newsletters' => self::items($newsletters),
            'sequences' => self::items($sequences),
            'segments' => self::items($segments),
            ...self::automationUsage($idsByCategory),
        ];
    }

    /**
     * @param  array<string, list<int>>  $idsByCategory
     * @return array{automations: list<UsageItem>, visual_automations: list<UsageItem>}
     */
    private static function automationUsage(array $idsByCategory): array
    {
        $automations = Automation::query()
            ->orderBy('id')
            ->get(['id', 'name', 'condition', 'actions'])
            ->filter(fn (Automation $automation): bool => self::stepsUse([$automation->condition, ...($automation->actions ?? [])], $idsByCategory))
            ->map(fn (Automation $automation): array => ['id' => $automation->id, 'name' => (string) $automation->name]);

        $visualAutomations = VisualAutomation::query()
            ->orderBy('id')
            ->get(['id', 'name', 'workflow'])
            ->filter(fn (VisualAutomation $automation): bool => self::stepsUse(
                VisualAutomationWorkflowValidator::steps($automation->workflow),
                $idsByCategory,
            ))
            ->map(fn (VisualAutomation $automation): array => ['id' => $automation->id, 'name' => (string) $automation->name]);

        return [
            'automations' => self::items($automations),
            'visual_automations' => self::items($visualAutomations),
        ];
    }

    /**
     * Whether one of the filters selects one of the ids of its category.
     *
     * @param  array<string, list<int>>  $idsByCategory
     */
    private static function filtersUse(mixed $filters, array $idsByCategory): bool
    {
        foreach (is_array($filters) ? $filters : [] as $filter) {
            if (! is_array($filter)) {
                continue;
            }

            $ids = $idsByCategory[(string) ($filter['category'] ?? '')] ?? [];

            if ($ids !== [] && self::containsId($filter['values'] ?? [], $ids)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether one of the automation steps keeps one of the ids. A step is
     * the condition or an action of an automation, or a trigger, an action,
     * a condition, a goal or an exit condition of a visual automation. Each
     * step has a type and a value.
     *
     * @param  array<int, mixed>  $steps
     * @param  array<string, list<int>>  $idsByCategory
     */
    private static function stepsUse(array $steps, array $idsByCategory): bool
    {
        foreach ($steps as $step) {
            if (! is_array($step)) {
                continue;
            }

            $type = $step['type'] ?? null;

            foreach (self::AUTOMATION_TYPES as $category => $types) {
                if (in_array($type, $types, true) && self::containsId([$step['value'] ?? null], $idsByCategory[$category] ?? [])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Filters and automations keep an id as an int or as a numeric string.
     *
     * @param  list<int>  $ids
     */
    private static function containsId(mixed $values, array $ids): bool
    {
        foreach (is_array($values) ? $values : [] as $value) {
            if (is_numeric($value) && in_array((int) $value, $ids, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  Collection<int, UsageItem>  $items
     * @return list<UsageItem>
     */
    private static function items(Collection $items): array
    {
        return $items->values()->all();
    }
}

<?php

namespace App\Support;

use App\Models\VisualAutomation;
use App\Models\VisualAutomationContactStep;
use App\Services\VisualAutomationConditionEvaluator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Describes each node of a visual automation in plain words, with the next
 * steps and the number of contacts at the node now. The MCP tools use it, so
 * an AI agent can read a workflow without the graph JSON.
 */
class VisualAutomationNodeSummary
{
    /**
     * The sentence of each known node kind. "%s" is the record of the node.
     * A kind that is not in this list gets a sentence from its name.
     *
     * @var array<string, string>
     */
    private const PHRASES = [
        'contact_added_to_list' => 'When a contact is added to %s',
        'removed_from_list' => 'When a contact is removed from %s',
        'tag_added' => 'When %s is added to a contact',
        'removed_tag' => 'When %s is removed from a contact',
        'added_to_sequence' => 'When a contact is added to %s',
        'sequence_finished' => 'When a contact finishes %s',
        'attribute_changed' => 'When a custom attribute of the contact changes',
        'contact_subscribed' => 'When a contact confirms a subscription for the first time',
        'contact_resubscribed' => 'When an unsubscribed contact subscribes again',
        'api' => 'When an API call starts the automation for a contact',
        'link_clicked' => 'When a contact clicks the link with the name in "link_name"',
        'add_tag' => 'Add %s to the contact',
        'remove_tag' => 'Remove %s from the contact',
        'add_list' => 'Add the contact to %s',
        'remove_list' => 'Remove the contact from %s',
        'add_sequence' => 'Add the contact to %s, then wait until the contact finishes it',
        'unsubscribe_contact' => 'Unsubscribe the contact',
        'webhook' => 'Send the contact data to a webhook address',
        'set_attribute' => 'Set a custom attribute of the contact',
        'remove_from_sequence' => 'Remove the contact from %s',
        'exit_automation' => 'End the automation for the contact',
        'start_automation' => 'Start %s for the contact',
        'send_email' => 'Send %s to the contact',
        'has_tag' => 'Does the contact have %s?',
        'not_has_tag' => 'Does the contact not have %s?',
        'in_list' => 'Is the contact on %s?',
        'not_in_list' => 'Is the contact not on %s?',
        'subscribed_to_topic' => 'Is the contact subscribed to %s?',
        'not_subscribed_to_topic' => 'Is the contact not subscribed to %s?',
        'in_sequence' => 'Is the contact in %s?',
        'not_in_sequence' => 'Is the contact not in %s?',
        'attribute' => 'Does a custom attribute of the contact match?',
        'in_segment' => 'Does the contact match %s?',
        'not_in_segment' => 'Does the contact not match %s?',
        'random_split' => 'Send a percent of the contacts to Yes at random',
        'opened_email' => 'Did the contact open an email in the set number of days? If the condition names %s, only its emails count. With no sequence, any email counts',
        'clicked_email' => 'Did the contact click a link in an email in the set number of days? If the condition names %s, only its emails count. With no sequence, any email counts',
    ];

    /**
     * The verb of each engagement condition, for the sentence of a node.
     *
     * @var array<string, string>
     */
    private const ENGAGEMENT_VERBS = [
        'opened_email' => 'open',
        'clicked_email' => 'click a link in',
    ];

    /**
     * @return list<array{step: int, id: string, type: string, kind: string|null, value: mixed, record: array{type: string, id: int|null, name: string|null}|null, description: string, next: list<array{step: int|null, node_id: string, branch: string|null}>, contacts_now: int}>
     */
    public function describe(VisualAutomation $automation): array
    {
        $nodes = array_values(array_filter($automation->workflow['nodes'] ?? [], is_array(...)));
        $steps = [];

        foreach ($nodes as $index => $node) {
            if (is_string($node['id'] ?? null)) {
                $steps[$node['id']] = $index + 1;
            }
        }

        $names = $this->recordNames($nodes);
        $counts = $this->contactsAtNodes($automation);
        $summary = [];

        foreach ($nodes as $index => $node) {
            $id = (string) ($node['id'] ?? '');
            $type = (string) ($node['type'] ?? '');
            $kind = VisualAutomationWorkflowValidator::kindOf($node);
            $record = $this->record($kind, data_get($node, 'data.value'), $names);
            $next = $this->nextSteps($automation, $id, $steps);

            $summary[] = [
                'step' => $index + 1,
                'id' => $id,
                'type' => $type,
                'kind' => $kind,
                'value' => data_get($node, 'data.value'),
                'record' => $record,
                'description' => $this->sentence($index + 1, $type, $kind, $node, $record, $next),
                'next' => $next,
                'contacts_now' => $counts[$id] ?? 0,
            ];
        }

        return $summary;
    }

    /**
     * What a node kind does, with a placeholder for its record, for example
     * "Add the tag to the contact."
     */
    public static function kindDescription(string $kind): string
    {
        $record = VisualAutomationWorkflowCatalog::recordOf($kind);
        $sentence = sprintf(self::phrase($kind, $record), $record === null ? '' : "the {$record}");

        return str_ends_with($sentence, '?') ? $sentence : $sentence.'.';
    }

    /**
     * The number of contacts with a pending or a waiting step at each node.
     *
     * @return array<string, int>
     */
    public function contactsAtNodes(VisualAutomation $automation): array
    {
        return VisualAutomationContactStep::query()
            ->whereHas('enrollment', fn ($query) => $query->where('visual_automation_id', $automation->id))
            ->whereIn('status', [VisualAutomationContactStep::STATUS_PENDING, VisualAutomationContactStep::STATUS_WAITING])
            ->selectRaw('node_id, count(*) as aggregate')
            ->groupBy('node_id')
            ->pluck('aggregate', 'node_id')
            ->map(fn ($count): int => (int) $count)
            ->all();
    }

    /**
     * @param  list<array<mixed>>  $nodes
     * @return array<string, array<int, string|null>>
     */
    private function recordNames(array $nodes): array
    {
        $ids = [];

        foreach ($nodes as $node) {
            $record = VisualAutomationWorkflowCatalog::recordOf(VisualAutomationWorkflowValidator::kindOf($node));
            $value = data_get($node, 'data.value');

            if ($record !== null && is_numeric($value)) {
                $ids[$record][] = (int) $value;
            }
        }

        $names = [];

        foreach ($ids as $record => $recordIds) {
            /** @var class-string<Model>|null $model */
            $model = VisualAutomationWorkflowValidator::MODELS[$record] ?? null;

            $names[$record] = $model === null ? [] : $model::query()
                ->whereKey(array_unique($recordIds))
                ->get()
                ->mapWithKeys(fn (Model $item): array => [(int) $item->getKey() => $item->getAttribute('name') ?? $item->getAttribute('title')])
                ->all();
        }

        return $names;
    }

    /**
     * @param  array<string, array<int, string|null>>  $names
     * @return array{type: string, id: int|null, name: string|null}|null
     */
    private function record(?string $kind, mixed $value, array $names): ?array
    {
        $record = VisualAutomationWorkflowCatalog::recordOf($kind);

        if ($record === null) {
            return null;
        }

        $id = is_numeric($value) ? (int) $value : null;

        return ['type' => $record, 'id' => $id, 'name' => $id === null ? null : ($names[$record][$id] ?? null)];
    }

    /**
     * @param  array<string, int>  $steps
     * @return list<array{step: int|null, node_id: string, branch: string|null}>
     */
    private function nextSteps(VisualAutomation $automation, string $nodeId, array $steps): array
    {
        return array_map(fn (array $edge): array => [
            'step' => $steps[$edge['target'] ?? ''] ?? null,
            'node_id' => (string) ($edge['target'] ?? ''),
            'branch' => $edge['sourceHandle'] ?? null,
        ], $automation->outgoingEdges($nodeId));
    }

    /**
     * @param  array<mixed>  $node
     * @param  array{type: string, id: int|null, name: string|null}|null  $record
     * @param  list<array{step: int|null, node_id: string, branch: string|null}>  $next
     */
    private function sentence(int $step, string $type, ?string $kind, array $node, ?array $record, array $next): string
    {
        $action = $this->action($type, $kind, $node, $record);
        $text = 'Step '.$step.' ('.Str::headline($type).'): '.$action.(str_ends_with($action, '?') ? '' : '.');

        if ($next === []) {
            return $text.' Then the workflow ends.';
        }

        $parts = array_map(function (array $edge): string {
            $target = $edge['step'] === null ? "node {$edge['node_id']}" : "step {$edge['step']}";

            return $edge['branch'] === null ? "Then {$target}." : ucfirst($edge['branch']).": {$target}.";
        }, $next);

        return $text.' '.implode(' ', $parts);
    }

    /**
     * @param  array<mixed>  $node
     * @param  array{type: string, id: int|null, name: string|null}|null  $record
     */
    private function action(string $type, ?string $kind, array $node, ?array $record): string
    {
        if ($type === 'delay') {
            $duration = (int) data_get($node, 'data.duration', 1);
            $unit = (string) data_get($node, 'data.unit', 'days');

            return 'Wait '.$duration.' '.($duration === 1 ? Str::singular($unit) : $unit);
        }

        if ($kind === null && VisualAutomationWorkflowCatalog::kindKey($type) === null) {
            return 'Settings '.json_encode($node['data'] ?? (object) []);
        }

        if ($kind === null) {
            return 'No type selected';
        }

        if ($kind === VisualAutomationLinkTriggerRules::KIND) {
            return 'When a contact clicks the link named "'.(VisualAutomationLinkTriggerRules::normalizedName($node) ?? '').'"';
        }

        if (isset(self::ENGAGEMENT_VERBS[$kind])) {
            return $this->engagementQuestion(self::ENGAGEMENT_VERBS[$kind], data_get($node, 'data.days'), $record);
        }

        return sprintf(self::phrase($kind, $record['type'] ?? null), $this->recordText($record, $type));
    }

    /**
     * The question of an opened_email or clicked_email condition. With no
     * sequence, the engine counts each email that the account sent to the
     * contact, for example a newsletter, a sequence email or an automation
     * email. With no valid number of days, the engine always takes No.
     *
     * @param  array{type: string, id: int|null, name: string|null}|null  $record
     */
    private function engagementQuestion(string $verb, mixed $days, ?array $record): string
    {
        $emails = ($record['id'] ?? null) === null ? 'any email' : 'an email of '.$this->recordText($record, 'condition');
        $days = filter_var($days, FILTER_VALIDATE_INT);

        if (! is_int($days) || $days < 1 || $days > VisualAutomationConditionEvaluator::MAX_ENGAGEMENT_DAYS) {
            return "Did the contact {$verb} {$emails}? No number of days is set, so the answer is always No";
        }

        return "Did the contact {$verb} {$emails} in the last {$days} ".($days === 1 ? 'day' : 'days').'?';
    }

    /**
     * The sentence of a known kind, or a sentence from the name of a new kind.
     */
    private static function phrase(string $kind, ?string $record): string
    {
        return self::PHRASES[$kind] ?? Str::ucfirst(Str::lower(Str::headline($kind))).($record === null ? '' : ': %s');
    }

    /**
     * @param  array{type: string, id: int|null, name: string|null}|null  $record
     */
    private function recordText(?array $record, string $type): string
    {
        if ($record === null) {
            return '';
        }

        if ($record['id'] === null) {
            return $type === 'trigger' ? "any {$record['type']}" : "no {$record['type']}";
        }

        if ($record['name'] === null) {
            return "the {$record['type']} #{$record['id']} (deleted)";
        }

        return "the {$record['type']} \"{$record['name']}\" (#{$record['id']})";
    }
}

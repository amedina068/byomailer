<?php

namespace App\Support;

use App\Models\MailList;
use App\Models\Segment;
use App\Models\Sequence;
use App\Models\Tag;
use App\Models\Topic;
use App\Models\VisualAutomation;
use App\Models\VisualAutomationEmail;
use App\Services\SsrfGuard;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/**
 * The rules of a visual automation workflow. The save request and the
 * activation check share them, so a stored workflow passes the same checks
 * again before it goes live.
 *
 * The engine follows each edge from a node to the next node. It does not
 * support a join: when a second path arrives at a node that already has a
 * step, the engine drops it. So each node has at most one incoming edge, and
 * the graph has no cycle.
 */
class VisualAutomationWorkflowValidator
{
    public const MAX_NODES = 200;

    public const MAX_EDGES = 200;

    /**
     * The data key that holds the kind of each node type. A delay has no kind.
     *
     * @var array<string, string>
     */
    public const TYPE_KEYS = [
        'trigger' => 'trigger_type',
        'action' => 'action_type',
        'condition' => 'condition_type',
    ];

    public const TRIGGER_TYPES = [
        'contact_added_to_list', 'removed_from_list',
        'tag_added', 'removed_tag',
        'added_to_sequence', 'sequence_finished',
        'attribute_changed', 'contact_subscribed', 'contact_resubscribed', 'api',
        VisualAutomationLinkTriggerRules::KIND,
    ];

    /**
     * The most triggers of one workflow. Each trigger is an entry point.
     */
    public const MAX_TRIGGERS = 5;

    public const ACTION_TYPES = [
        'add_tag', 'remove_tag',
        'add_list', 'remove_list',
        'add_sequence', 'unsubscribe_contact',
        'webhook', 'set_attribute', 'remove_from_sequence',
        'exit_automation', 'start_automation',
        'send_email',
    ];

    public const CONDITION_TYPES = [
        'has_tag', 'not_has_tag',
        'in_list', 'not_in_list',
        'subscribed_to_topic', 'not_subscribed_to_topic',
        'in_sequence', 'not_in_sequence',
        'opened_email', 'clicked_email',
        'attribute',
        'in_segment', 'not_in_segment',
        'random_split',
    ];

    /**
     * The longest delay for each unit: one year.
     *
     * @var array<string, int>
     */
    public const MAX_DELAY = ['minutes' => 525600, 'hours' => 8760, 'days' => 365];

    /**
     * The node kinds whose value is the id of a record, by the name of the record.
     *
     * @var array<string, list<string>>
     */
    public const REFERENCES = [
        'tag' => ['add_tag', 'remove_tag', 'has_tag', 'not_has_tag', 'tag_added', 'removed_tag'],
        'list' => ['add_list', 'remove_list', 'in_list', 'not_in_list', 'contact_added_to_list', 'removed_from_list'],
        'topic' => ['subscribed_to_topic', 'not_subscribed_to_topic'],
        'sequence' => ['add_sequence', 'in_sequence', 'not_in_sequence', 'added_to_sequence', 'sequence_finished', 'remove_from_sequence', 'opened_email', 'clicked_email'],
        'automation' => ['start_automation'],
        'segment' => ['in_segment', 'not_in_segment'],
        'email' => ['send_email'],
    ];

    /**
     * @var array<string, class-string<Model>>
     */
    public const MODELS = [
        'tag' => Tag::class,
        'list' => MailList::class,
        'topic' => Topic::class,
        'sequence' => Sequence::class,
        'automation' => VisualAutomation::class,
        'segment' => Segment::class,
        'email' => VisualAutomationEmail::class,
    ];

    /**
     * The attribute names that a set_attribute action cannot use. They are
     * columns of the contact, not custom attributes.
     */
    public const RESERVED_ATTRIBUTE_KEYS = ['name', 'email'];

    /**
     * The attribute fields have one field rule for every node type. It
     * allows the longest value of all types: the value of an attribute
     * condition. The node checks add the rules of each type: the
     * set_attribute action (validateAttribute) and the attribute condition
     * (VisualAutomationConditionRules).
     */
    public const MAX_ATTRIBUTE_KEY_LENGTH = 255;

    public const MAX_SET_ATTRIBUTE_VALUE_LENGTH = 255;

    /**
     * The node types that can have an `attribute_key`. For the
     * attribute_changed trigger, the name is optional and has no character
     * rule, because it must match the name of an attribute that exists.
     */
    public const ATTRIBUTE_KEY_KINDS = ['set_attribute', 'attribute', 'attribute_changed'];

    public const ATTRIBUTE_KEY_OWNER_MESSAGE = 'Only the attribute trigger, the attribute condition and the "Set attribute" action can have an attribute name.';

    public const MAX_URL_LENGTH = 2048;

    public const SELF_START_MESSAGE = 'An automation cannot start itself. Select another automation.';

    public function __construct(private readonly SsrfGuard $ssrfGuard) {}

    /**
     * @return array<string, array<mixed>>
     */
    public static function rules(): array
    {
        $nodeType = 'workflow.nodes.*.type';

        return [
            'workflow' => ['required', 'array'],
            'workflow.nodes' => ['required', 'array', 'min:1', 'max:'.self::MAX_NODES],
            'workflow.nodes.*.id' => ['required', 'string', 'max:255', 'distinct'],
            'workflow.nodes.*.type' => ['required', Rule::in(['trigger', 'condition', 'action', 'delay'])],
            'workflow.nodes.*.position' => ['required', 'array'],
            'workflow.nodes.*.position.x' => ['required', 'numeric'],
            'workflow.nodes.*.position.y' => ['required', 'numeric'],
            'workflow.nodes.*.data' => ['nullable', 'array'],
            'workflow.nodes.*.data.trigger_type' => ["required_if:{$nodeType},trigger", "prohibited_unless:{$nodeType},trigger", 'nullable', 'string', Rule::in(self::TRIGGER_TYPES)],
            'workflow.nodes.*.data.action_type' => ["required_if:{$nodeType},action", "prohibited_unless:{$nodeType},action", 'nullable', 'string', Rule::in(self::ACTION_TYPES)],
            'workflow.nodes.*.data.condition_type' => ["required_if:{$nodeType},condition", "prohibited_unless:{$nodeType},condition", 'nullable', 'string', Rule::in(self::CONDITION_TYPES)],
            'workflow.nodes.*.data.value' => ['nullable', 'integer'],
            'workflow.nodes.*.data.duration' => ['nullable', 'integer', 'min:1'],
            'workflow.nodes.*.data.unit' => ['nullable', 'string', Rule::in(array_keys(self::MAX_DELAY))],
            'workflow.nodes.*.data.url' => ['nullable', 'string', 'max:'.self::MAX_URL_LENGTH],
            'workflow.nodes.*.data.attribute_key' => ['nullable', 'string', 'max:'.self::MAX_ATTRIBUTE_KEY_LENGTH],
            'workflow.nodes.*.data.attribute_value' => ['nullable', 'string', 'max:'.VisualAutomationConditionRules::MAX_ATTRIBUTE_VALUE],
            'workflow.edges' => ['present', 'array', 'max:'.self::MAX_EDGES],
            'workflow.edges.*.id' => ['required', 'string', 'max:255', 'distinct'],
            'workflow.edges.*.source' => ['required', 'string', 'max:255'],
            'workflow.edges.*.target' => ['required', 'string', 'max:255'],
            'workflow.edges.*.sourceHandle' => ['nullable', 'string', Rule::in(['yes', 'no'])],
            'workflow.edges.*.targetHandle' => ['nullable', 'string', 'max:255'],
            ...VisualAutomationConditionRules::rules(),
            ...VisualAutomationGoalRules::rules(),
            ...VisualAutomationLinkTriggerRules::rules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        $messages = [
            'workflow.nodes.max' => 'A workflow can have at most '.self::MAX_NODES.' steps.',
            'workflow.edges.max' => 'A workflow can have at most '.self::MAX_EDGES.' connections.',
            'workflow.nodes.*.id.distinct' => 'Each step must have a different id.',
            'workflow.edges.*.id.distinct' => 'Each connection must have a different id.',
            ...VisualAutomationConditionRules::messages(),
            ...VisualAutomationGoalRules::messages(),
            ...VisualAutomationLinkTriggerRules::messages(),
        ];

        foreach (self::TYPE_KEYS as $nodeType => $key) {
            $messages["workflow.nodes.*.data.{$key}.required_if"] = "Select the type of each {$nodeType}.";
            $messages["workflow.nodes.*.data.{$key}.prohibited_unless"] = "Only a {$nodeType} can have a {$key}.";
        }

        return $messages;
    }

    /**
     * The kind of the node, read from the data key of its node type. A
     * trigger reads only `trigger_type`, so another type key cannot change
     * the record that the value points to.
     *
     * @param  array<mixed>  $node
     */
    public static function kindOf(array $node): ?string
    {
        $type = $node['type'] ?? null;
        $key = is_string($type) ? (self::TYPE_KEYS[$type] ?? null) : null;
        $data = $node['data'] ?? null;
        $kind = $key !== null && is_array($data) ? ($data[$key] ?? null) : null;

        return is_string($kind) ? $kind : null;
    }

    /**
     * The kind and the value of each trigger, action, condition, goal and
     * exit condition, for code that looks for the records that a workflow uses.
     *
     * @return list<array{type: string, value: mixed}>
     */
    public static function steps(mixed $workflow): array
    {
        $steps = [];

        foreach (self::arrays(data_get($workflow, 'nodes')) ?? [] as $node) {
            $kind = self::kindOf($node);

            if ($kind !== null) {
                $steps[] = ['type' => $kind, 'value' => data_get($node, 'data.value')];
            }
        }

        return [...$steps, ...VisualAutomationGoalRules::steps($workflow)];
    }

    /**
     * Check the graph and the records of the workflow. The field rules run
     * first. A workflow whose nodes or edges are not lists has errors from
     * the field rules already, so this check stops.
     */
    public function validate(Validator $validator, mixed $workflow, int $clientId, ?int $automationId = null): void
    {
        $nodes = self::arrays(data_get($workflow, 'nodes'));
        $edges = self::arrays(data_get($workflow, 'edges'));

        if ($nodes === null || $edges === null) {
            return;
        }

        $this->validateTrigger($validator, $nodes);
        $this->validateEdges($validator, $nodes, $edges);
        $this->validateNodeData($validator, $nodes);
        $this->validateActionSettings($validator, $nodes, $automationId);
        $this->validateAttributeKeyOwners($validator, $nodes);
        VisualAutomationConditionRules::validate($validator, $nodes);
        VisualAutomationLinkTriggerRules::validate($validator, $nodes);
        $this->validateReferences($validator, $nodes, $clientId);
        VisualAutomationEmailRules::validate($validator, $nodes, $clientId, $automationId);
        VisualAutomationGoalRules::validate($validator, $workflow, $clientId);
    }

    /**
     * @param  array<int|string, array<mixed>>  $nodes
     */
    private function validateTrigger(Validator $validator, array $nodes): void
    {
        $triggerCount = collect($nodes)->where('type', 'trigger')->count();

        if ($triggerCount === 0 || $triggerCount > self::MAX_TRIGGERS) {
            $validator->errors()->add('workflow.nodes', 'A workflow must have 1 to '.self::MAX_TRIGGERS.' triggers.');
        }
    }

    /**
     * @param  array<int|string, array<mixed>>  $nodes
     * @param  array<int|string, array<mixed>>  $edges
     */
    private function validateEdges(Validator $validator, array $nodes, array $edges): void
    {
        $nodeTypes = $this->nodeTypes($nodes);
        $seen = [];
        $targets = [];
        $next = [];

        foreach ($edges as $index => $edge) {
            $source = $edge['source'] ?? null;
            $target = $edge['target'] ?? null;
            $handle = $edge['sourceHandle'] ?? null;
            $sourceType = is_string($source) ? ($nodeTypes[$source] ?? null) : null;
            $targetType = is_string($target) ? ($nodeTypes[$target] ?? null) : null;

            if ($sourceType === null) {
                $validator->errors()->add("workflow.edges.{$index}.source", 'Edge references a non-existent source node.');
            }

            if ($targetType === null) {
                $validator->errors()->add("workflow.edges.{$index}.target", 'Edge references a non-existent target node.');
            }

            if ($sourceType === null || $targetType === null) {
                continue;
            }

            foreach ($this->edgeProblems($sourceType, $targetType, $handle) as $field => $message) {
                $validator->errors()->add("workflow.edges.{$index}.{$field}", $message);
            }

            $key = json_encode([$source, $target, $handle]);

            if (isset($seen[$key])) {
                $validator->errors()->add("workflow.edges.{$index}", 'The workflow connects the same two steps two times.');

                continue;
            }

            if (isset($targets[$target])) {
                $validator->errors()->add("workflow.edges.{$index}.target", 'A step can have only one previous step. Two paths cannot join.');
            }

            $seen[$key] = true;
            $targets[$target] = true;
            $next[$source][] = $target;
        }

        if ($this->hasCycle(array_keys($nodeTypes), $next)) {
            $validator->errors()->add('workflow.edges', 'The workflow cannot loop back to an earlier step.');
        }
    }

    /**
     * @return array<string, string>
     */
    private function edgeProblems(string $sourceType, string $targetType, mixed $handle): array
    {
        $problems = [];

        if ($targetType === 'trigger') {
            $problems['target'] = 'A step cannot connect back to the trigger.';
        }

        if ($sourceType === 'condition' && ! in_array($handle, ['yes', 'no'], true)) {
            $problems['sourceHandle'] = 'Each path from a condition must start at its Yes or its No branch.';
        }

        if ($sourceType !== 'condition' && $handle !== null) {
            $problems['sourceHandle'] = 'Only a condition has Yes and No branches.';
        }

        return $problems;
    }

    /**
     * Kahn's algorithm: remove the nodes with no incoming edge until none is
     * left. A node that stays is on a cycle.
     *
     * @param  list<string>  $nodeIds
     * @param  array<string, list<string>>  $next
     */
    private function hasCycle(array $nodeIds, array $next): bool
    {
        $incoming = array_fill_keys($nodeIds, 0);

        foreach ($next as $targets) {
            foreach ($targets as $target) {
                $incoming[$target]++;
            }
        }

        $queue = array_keys(array_filter($incoming, fn (int $count): bool => $count === 0));
        $removed = 0;

        while ($queue !== []) {
            $nodeId = array_pop($queue);
            $removed++;

            foreach ($next[$nodeId] ?? [] as $target) {
                if (--$incoming[$target] === 0) {
                    $queue[] = $target;
                }
            }
        }

        return $removed < count($nodeIds);
    }

    /**
     * An action or a condition must point to a record. The
     * "unsubscribe_contact" action, the attribute condition and the random
     * split have no record. For an engagement condition, the sequence is
     * optional. A trigger with no value starts for each record.
     *
     * @param  array<int|string, array<mixed>>  $nodes
     */
    private function validateNodeData(Validator $validator, array $nodes): void
    {
        foreach ($nodes as $index => $node) {
            $type = $node['type'] ?? null;
            $record = $this->recordOf(self::kindOf($node));

            if ($record !== null && $type !== 'trigger' && ! VisualAutomationConditionRules::valueIsOptional(self::kindOf($node)) && ! VisualAutomationEmailRules::handles(self::kindOf($node)) && data_get($node, 'data.value') === null) {
                $article = $record === 'automation' ? 'an' : 'a';
                $validator->errors()->add("workflow.nodes.{$index}.data.value", "A step has no {$record}. Select {$article} {$record} in each step, or create one first.");
            }

            $unit = data_get($node, 'data.unit') ?? 'days';
            $duration = data_get($node, 'data.duration');
            $maxDuration = is_string($unit) ? (self::MAX_DELAY[$unit] ?? null) : null;

            if ($type === 'delay' && $maxDuration !== null && is_numeric($duration) && $duration > $maxDuration) {
                $validator->errors()->add("workflow.nodes.{$index}.data.duration", 'A delay can be at most 365 days, 8760 hours or 525600 minutes.');
            }
        }
    }

    /**
     * The settings of the actions that have no record: the address of a
     * webhook and the attribute of a set_attribute action. A
     * start_automation action cannot start its own automation.
     *
     * @param  array<int|string, array<mixed>>  $nodes
     */
    private function validateActionSettings(Validator $validator, array $nodes, ?int $automationId): void
    {
        foreach ($nodes as $index => $node) {
            $prefix = "workflow.nodes.{$index}.data";

            match (self::kindOf($node)) {
                'webhook' => $this->validateWebhookUrl($validator, $prefix, data_get($node, 'data.url')),
                'set_attribute' => $this->validateAttribute($validator, $prefix, data_get($node, 'data.attribute_key'), data_get($node, 'data.attribute_value')),
                'start_automation' => $this->validateStartTarget($validator, $prefix, data_get($node, 'data.value'), $automationId),
                default => null,
            };
        }
    }

    /**
     * The field rules check the type and the length of `attribute_key`. Each
     * attribute node type adds its own rules. The other node types cannot
     * have the field.
     *
     * @param  array<int|string, array<mixed>>  $nodes
     */
    private function validateAttributeKeyOwners(Validator $validator, array $nodes): void
    {
        foreach ($nodes as $index => $node) {
            $key = data_get($node, 'data.attribute_key');

            if ($key !== null && $key !== '' && ! in_array(self::kindOf($node), self::ATTRIBUTE_KEY_KINDS, true)) {
                $validator->errors()->add("workflow.nodes.{$index}.data.attribute_key", self::ATTRIBUTE_KEY_OWNER_MESSAGE);
            }
        }
    }

    /**
     * The address must be https and must resolve to a public IP. The
     * delivery checks the address again, because DNS can change.
     */
    private function validateWebhookUrl(Validator $validator, string $prefix, mixed $url): void
    {
        if (! is_string($url) || $url === '') {
            $validator->errors()->add("{$prefix}.url", 'Enter the https address of the webhook.');
        } elseif (strlen($url) <= self::MAX_URL_LENGTH && ! $this->ssrfGuard->isSafe($url)) {
            $validator->errors()->add("{$prefix}.url", 'The webhook address must be a public https address. Private, local and cloud metadata addresses are not allowed.');
        }
    }

    /**
     * The same name and value rules as the custom attributes of a contact.
     * The field rules check the type and the length of the name.
     */
    private function validateAttribute(Validator $validator, string $prefix, mixed $key, mixed $value): void
    {
        $name = is_string($key) ? trim($key) : '';

        if ($name === '') {
            $validator->errors()->add("{$prefix}.attribute_key", 'Enter the name of the attribute.');
        } elseif (in_array(mb_strtolower($name), self::RESERVED_ATTRIBUTE_KEYS, true)) {
            $validator->errors()->add("{$prefix}.attribute_key", "The attribute name \"{$name}\" is reserved. Use another name.");
        }

        if ($value === null || $value === '') {
            $validator->errors()->add("{$prefix}.attribute_value", 'Enter the value of the attribute.');
        } elseif (is_string($value) && mb_strlen($value) > self::MAX_SET_ATTRIBUTE_VALUE_LENGTH) {
            $validator->errors()->add("{$prefix}.attribute_value", 'Enter a value of at most '.self::MAX_SET_ATTRIBUTE_VALUE_LENGTH.' characters.');
        }
    }

    /**
     * A new automation has no id yet, so it cannot point to itself.
     */
    private function validateStartTarget(Validator $validator, string $prefix, mixed $targetId, ?int $automationId): void
    {
        if ($automationId !== null && is_numeric($targetId) && (int) $targetId === $automationId) {
            $validator->errors()->add("{$prefix}.value", self::SELF_START_MESSAGE);
        }
    }

    /**
     * Each tag, list, topic, sequence, automation and segment of the workflow must exist in the account.
     *
     * @param  array<int|string, array<mixed>>  $nodes
     */
    private function validateReferences(Validator $validator, array $nodes, int $clientId): void
    {
        $ids = [];

        foreach ($nodes as $node) {
            $record = $this->recordOf(self::kindOf($node));
            $value = data_get($node, 'data.value');

            if ($record !== null && ! VisualAutomationEmailRules::handles(self::kindOf($node)) && is_numeric($value)) {
                $ids[$record][(int) $value] = true;
            }
        }

        foreach ($ids as $record => $recordIds) {
            $model = self::MODELS[$record];
            $found = $model::query()
                ->where('client_id', $clientId)
                ->whereKey(array_keys($recordIds))
                ->count();

            if ($found !== count($recordIds)) {
                $validator->errors()->add('workflow.nodes', "One or more selected {$record}s are deleted or do not belong to your account.");
            }
        }
    }

    private function recordOf(?string $kind): ?string
    {
        foreach (self::REFERENCES as $record => $kinds) {
            if (in_array($kind, $kinds, true)) {
                return $record;
            }
        }

        return null;
    }

    /**
     * @param  array<int|string, array<mixed>>  $nodes
     * @return array<string, string>
     */
    private function nodeTypes(array $nodes): array
    {
        $types = [];

        foreach ($nodes as $node) {
            if (is_string($node['id'] ?? null) && is_string($node['type'] ?? null)) {
                $types[$node['id']] ??= $node['type'];
            }
        }

        return $types;
    }

    /**
     * The items of a list that are arrays, or null when the value is not a list.
     *
     * @return array<int|string, array<mixed>>|null
     */
    private static function arrays(mixed $items): ?array
    {
        return is_array($items) ? array_filter($items, is_array(...)) : null;
    }
}

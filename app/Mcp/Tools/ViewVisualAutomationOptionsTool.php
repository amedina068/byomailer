<?php

namespace App\Mcp\Tools;

use App\Models\MailList;
use App\Models\Segment;
use App\Models\Sequence;
use App\Models\Tag;
use App\Models\Topic;
use App\Support\LinkNameCatalog;
use App\Support\VisualAutomationGoalRules;
use App\Support\VisualAutomationNodeSummary;
use App\Support\VisualAutomationWorkflowCatalog;
use App\Support\VisualAutomationWorkflowValidator;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Describe the building blocks of a visual automation workflow for the authenticated account: the node types, the trigger, action and condition kinds with the record that each "value" points to, every key of the node "data" object with its rules, the graph rules, the goals and exit conditions, an example workflow, and the tags, lists, topics, sequences and segments of the account with their ids, and the link names that its emails use. Call it before create-visual-automation and update-visual-automation.')]
class ViewVisualAutomationOptionsTool extends Tool
{
    protected string $name = 'view-visual-automation-options';

    /**
     * @var list<string>
     */
    private const GRAPH_RULES = [
        'A workflow has 1 to 5 trigger nodes. Each trigger is an entry point with its own path. A contact enters through the first trigger, in node order, that matches the event.',
        'Each connection goes from a step to a next step. Nothing connects back to a trigger.',
        'Each step has at most one step before it. Two paths cannot join, and the workflow cannot loop.',
        'A connection from a condition starts at its "yes" or its "no" branch (sourceHandle). Other connections have no sourceHandle.',
        'Each action and condition points to a record with "value". A kind with no record has no value: the unsubscribe_contact, exit_automation, webhook and set_attribute actions, and the attribute and random_split conditions. For opened_email and clicked_email, the sequence is optional.',
        'Only the set_attribute action, the attribute condition and the attribute_changed trigger can have "attribute_key". set_attribute needs a value of 1 to 255 characters and cannot use "name" or "email". The attribute condition allows letters, numbers, spaces, dots, dashes and underscores in the name, and a value of at most 1000 characters.',
        'A trigger with no value starts for each record of its kind, for example each list.',
        'A link_clicked trigger has no value. It needs "link_name": the name of a link, from 1 to 100 characters with a letter or a digit. It starts when a contact clicks a link with that name in an email. Name a link with data-bm-link="<name>" on its <a> tag. The trigger matches the name in lowercase with dashes, so "Black Friday" matches "black-friday". Only emails sent after the link got its name carry the name. Only this trigger can have "link_name".',
        'A delay waits "duration" times "unit". It can be at most 365 days, 8760 hours or 525600 minutes.',
        'A draft can be saved with draft sequences. To go live, each trigger needs a next step, and each "add_sequence" sequence must be live.',
        'A send_email action sends one email to the contact. Write the email with save-visual-automation-email and the node id of the step, then put the returned id in "value". The email must belong to the same automation and step. To go live, it needs a subject, content and a verified sender.',
        'The "reentry" setting of the automation (not of a step) decides if a contact can enter again: "never" (the default) or "after_exit", with "reentry_wait_days" from 0 to 365.',
        'The optional "goals" and "exit_conditions" lists of the workflow (not of a step) end the run of a contact. The engine checks them before each step and each minute, also during a delay. A contact that meets a goal leaves as converted. A goal wins over an exit condition. Re-entry then applies as after any other end.',
    ];

    public function handle(Request $request): Response|ResponseFactory
    {
        return Response::structured([
            'node_types' => array_map($this->nodeType(...), VisualAutomationWorkflowCatalog::nodeTypes()),
            'data_fields' => VisualAutomationWorkflowCatalog::dataFields(),
            'limits' => [
                'max_nodes' => VisualAutomationWorkflowValidator::MAX_NODES,
                'max_edges' => VisualAutomationWorkflowValidator::MAX_EDGES,
                'max_delay' => VisualAutomationWorkflowValidator::MAX_DELAY,
            ],
            'graph_rules' => self::GRAPH_RULES,
            'goals_and_exit_conditions' => $this->goalOptions(),
            'example_workflow' => $this->exampleWorkflow(),
            'available' => $this->availableRecords(),
        ]);
    }

    /**
     * @return array{type: string, kind_field: string|null, kinds: list<array{kind: string, description: string, value: string|null}>}
     */
    private function nodeType(string $type): array
    {
        $kinds = array_map(function (string $kind) use ($type): array {
            $record = VisualAutomationWorkflowCatalog::recordOf($kind);
            $value = match (true) {
                $record === null => null,
                $record === 'email' => 'The email id from save-visual-automation-email. A draft can leave it out. The automation needs it to go live.',
                $type === 'trigger' => "Optional {$record} id. Leave it out to start for each {$record}.",
                default => "Required {$record} id.",
            };

            return [
                'kind' => $kind,
                'description' => VisualAutomationNodeSummary::kindDescription($kind),
                'value' => $value,
            ];
        }, VisualAutomationWorkflowCatalog::kinds($type));

        return [
            'type' => $type,
            'kind_field' => VisualAutomationWorkflowCatalog::kindKey($type),
            'kinds' => $kinds,
        ];
    }

    /**
     * The keys, the limit and the rule types of the goals and the exit conditions.
     *
     * @return array{keys: list<string>, max_rules: int, types: list<array{type: string, description: string, value: string}>, example: array<string, list<array{type: string, value: int}>>}
     */
    private function goalOptions(): array
    {
        return [
            'keys' => VisualAutomationGoalRules::KEYS,
            'max_rules' => VisualAutomationGoalRules::MAX_RULES,
            'types' => array_map(fn (string $type): array => [
                'type' => $type,
                'description' => VisualAutomationNodeSummary::kindDescription($type),
                'value' => 'Required '.VisualAutomationWorkflowCatalog::recordOf($type).' id.',
            ], VisualAutomationWorkflowCatalog::ruleTypes()),
            'example' => [
                'goals' => [['type' => 'has_tag', 'value' => 12]],
                'exit_conditions' => [['type' => 'in_list', 'value' => 3]],
            ],
        ];
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function exampleWorkflow(): array
    {
        return [
            'nodes' => [
                ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => ['trigger_type' => 'tag_added', 'value' => 12]],
                ['id' => 'delay-1', 'type' => 'delay', 'position' => ['x' => 0, 'y' => 200], 'data' => ['duration' => 2, 'unit' => 'days']],
                ['id' => 'condition-1', 'type' => 'condition', 'position' => ['x' => 0, 'y' => 400], 'data' => ['condition_type' => 'in_list', 'value' => 3]],
                ['id' => 'action-1', 'type' => 'action', 'position' => ['x' => -200, 'y' => 600], 'data' => ['action_type' => 'add_sequence', 'value' => 7]],
                ['id' => 'action-2', 'type' => 'action', 'position' => ['x' => 200, 'y' => 600], 'data' => ['action_type' => 'add_list', 'value' => 3]],
            ],
            'edges' => [
                ['id' => 'edge-1', 'source' => 'trigger-1', 'target' => 'delay-1'],
                ['id' => 'edge-2', 'source' => 'delay-1', 'target' => 'condition-1'],
                ['id' => 'edge-3', 'source' => 'condition-1', 'target' => 'action-1', 'sourceHandle' => 'yes'],
                ['id' => 'edge-4', 'source' => 'condition-1', 'target' => 'action-2', 'sourceHandle' => 'no'],
            ],
        ];
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function availableRecords(): array
    {
        return [
            'tags' => Tag::query()->orderBy('name')->get(['id', 'name'])
                ->map(fn (Tag $tag): array => ['id' => $tag->id, 'name' => $tag->name])->all(),
            'lists' => MailList::query()->orderBy('name')->get(['id', 'name'])
                ->map(fn (MailList $list): array => ['id' => $list->id, 'name' => $list->name])->all(),
            'topics' => Topic::query()->orderBy('name')->get(['id', 'name', 'list_id'])
                ->map(fn (Topic $topic): array => ['id' => $topic->id, 'name' => $topic->name, 'list_id' => $topic->list_id])->all(),
            'sequences' => Sequence::query()->orderBy('name')->get(['id', 'name', 'status'])
                ->map(fn (Sequence $sequence): array => ['id' => $sequence->id, 'name' => $sequence->name, 'status' => $sequence->status->value])->all(),
            'segments' => Segment::query()->orderBy('name')->get(['id', 'name', 'archived_at'])
                ->map(fn (Segment $segment): array => ['id' => $segment->id, 'name' => $segment->name, 'archived' => $segment->archived_at !== null])->all(),
            'link_names' => LinkNameCatalog::names(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}

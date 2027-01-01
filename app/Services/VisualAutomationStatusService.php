<?php

namespace App\Services;

use App\Models\VisualAutomation;
use App\Rules\SequenceMustBeLive;
use App\Support\VisualAutomationEmailRules;
use App\Support\VisualAutomationWorkflowValidator;
use Illuminate\Contracts\Validation\Factory as ValidationFactory;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\MessageBag;
use Illuminate\Validation\ValidationException;

/**
 * Switches visual automations on and off. The activation checks the stored
 * workflow again with the rules of a save, because a tag, a list, a topic or
 * a sequence of the workflow can change or go away after the save.
 */
class VisualAutomationStatusService
{
    public const NO_FIRST_STEP_MESSAGE = 'Add a step after the trigger before the automation goes live.';

    /**
     * The name of each node type in a problem message.
     *
     * @var array<string, string>
     */
    private const NODE_TYPE_NAMES = [
        'trigger' => 'Trigger',
        'action' => 'Action',
        'condition' => 'Condition',
        'delay' => 'Delay',
    ];

    public function __construct(
        private readonly ValidationFactory $validationFactory,
        private readonly VisualAutomationWorkflowValidator $workflowValidator,
        private readonly VisualAutomationEmailRules $emailRules,
    ) {}

    /**
     * The reasons that stop the automation from going live. Empty when it can go live.
     *
     * @return list<string>
     */
    public function activationProblems(VisualAutomation $automation): array
    {
        $workflow = $automation->workflow;

        $validator = $this->validationFactory->make(
            ['workflow' => $workflow],
            VisualAutomationWorkflowValidator::rules(),
            VisualAutomationWorkflowValidator::messages(),
        );

        $validator->after(fn (Validator $validator) => $this->workflowValidator->validate($validator, $workflow, $automation->client_id, $automation->id));

        $problems = $this->describeProblems($validator->errors(), $workflow);

        if ($problems === []) {
            $problems = $this->triggersWithNoNextStep($automation);
        }

        if (! SequenceMustBeLive::allLive($this->sequenceIds($automation))) {
            $problems[] = SequenceMustBeLive::MESSAGE;
        }

        array_push($problems, ...$this->emailRules->activationProblems($automation));

        return array_values(array_unique($problems));
    }

    /**
     * Lock the automation, check its stored workflow, then write the status.
     * A save of the workflow locks the same row, so the check and the write
     * see the same workflow.
     *
     * @throws ValidationException
     */
    public function setStatus(VisualAutomation $automation, string $status): void
    {
        DB::transaction(function () use ($automation, $status): void {
            $locked = VisualAutomation::query()->lockForUpdate()->findOrFail($automation->id);

            if ($status === VisualAutomation::STATUS_LIVE) {
                $problems = $this->activationProblems($locked);

                if ($problems !== []) {
                    throw ValidationException::withMessages(['status' => implode(' ', $problems)]);
                }
            }

            $locked->update(['status' => $status]);
        });

        $automation->setAttribute('status', $status)->syncOriginalAttribute('status');
    }

    /**
     * The sequences that the "add_sequence" actions of the workflow add contacts to.
     *
     * @return list<int>
     */
    public function sequenceIds(VisualAutomation $automation): array
    {
        return collect(VisualAutomationWorkflowValidator::steps($automation->workflow))
            ->where('type', 'add_sequence')
            ->pluck('value')
            ->filter(fn ($id): bool => is_numeric($id))
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * The messages of the validator. A message about one step starts with
     * the step, for example "Step 3 (Delay):". A message about one
     * connection starts with the two steps that it connects.
     *
     * @return list<string>
     */
    public function describeProblems(MessageBag $errors, mixed $workflow): array
    {
        $problems = [];

        foreach ($errors->messages() as $key => $messages) {
            $subject = $this->subjectOf((string) $key, $workflow);

            foreach ($messages as $message) {
                $problems[] = $subject === null ? $message : "{$subject}: {$message}";
            }
        }

        return $problems;
    }

    /**
     * The step or the connection that an error key points to, or null when
     * the key has no node index and no edge index.
     */
    private function subjectOf(string $key, mixed $workflow): ?string
    {
        if (preg_match('/^workflow\.nodes\.(\d+)(\.|$)/', $key, $match) === 1) {
            return ucfirst($this->stepName($workflow, (int) $match[1]));
        }

        if (preg_match('/^workflow\.edges\.(\d+)(\.|$)/', $key, $match) === 1) {
            return $this->connectionName($workflow, (int) $match[1]);
        }

        return null;
    }

    /**
     * The position of the step in the workflow and its type, for example "step 3 (Delay)".
     */
    private function stepName(mixed $workflow, int $index): string
    {
        $type = data_get($workflow, "nodes.{$index}.type");
        $typeName = is_string($type) ? (self::NODE_TYPE_NAMES[$type] ?? null) : null;
        $name = 'step '.($index + 1);

        return $typeName === null ? $name : "{$name} ({$typeName})";
    }

    private function connectionName(mixed $workflow, int $index): string
    {
        $source = $this->nodeIndex($workflow, data_get($workflow, "edges.{$index}.source"));
        $target = $this->nodeIndex($workflow, data_get($workflow, "edges.{$index}.target"));

        if ($source === null || $target === null) {
            return 'Connection '.($index + 1);
        }

        return "The connection from {$this->stepName($workflow, $source)} to {$this->stepName($workflow, $target)}";
    }

    private function nodeIndex(mixed $workflow, mixed $nodeId): ?int
    {
        $nodes = data_get($workflow, 'nodes');

        if (! is_string($nodeId) || ! is_array($nodes)) {
            return null;
        }

        foreach ($nodes as $index => $node) {
            if (is_int($index) && is_array($node) && ($node['id'] ?? null) === $nodeId) {
                return $index;
            }
        }

        return null;
    }

    /**
     * Each trigger needs a step after it. When the workflow has more than one
     * trigger, the message names the trigger, for example "Step 3 (Trigger):".
     *
     * @return list<string>
     */
    private function triggersWithNoNextStep(VisualAutomation $automation): array
    {
        $triggers = $automation->triggerNodes();

        if ($triggers === []) {
            return [self::NO_FIRST_STEP_MESSAGE];
        }

        $problems = [];

        foreach ($triggers as $trigger) {
            if ($automation->outgoingEdges((string) $trigger['id']) !== []) {
                continue;
            }

            $index = $this->nodeIndex($automation->workflow, $trigger['id']);

            $problems[] = count($triggers) === 1 || $index === null
                ? self::NO_FIRST_STEP_MESSAGE
                : ucfirst($this->stepName($automation->workflow, $index)).': '.self::NO_FIRST_STEP_MESSAGE;
        }

        return $problems;
    }
}

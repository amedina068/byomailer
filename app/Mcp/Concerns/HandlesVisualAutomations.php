<?php

namespace App\Mcp\Concerns;

use App\Models\User;
use App\Models\VisualAutomation;
use App\Services\VisualAutomationStatusService;
use App\Support\VisualAutomationGoalRules;
use App\Support\VisualAutomationReentry;
use App\Support\VisualAutomationWorkflowCatalog;
use App\Support\VisualAutomationWorkflowValidator;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\Types\ArrayType;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

trait HandlesVisualAutomations
{
    /**
     * The visual automations of the account with their enrollment counts and project ids.
     *
     * @return Builder<VisualAutomation>
     */
    protected function visualAutomationQuery(): Builder
    {
        return VisualAutomation::query()->withEnrollmentCounts();
    }

    protected function visualAutomationNotFound(mixed $id): Response
    {
        return Response::error("No visual automation found with id {$id}. Use list-visual-automations to find the ids.");
    }

    /**
     * @return array{id: int, name: string, status: string, reentry: string, reentry_wait_days: int|null, enrolled_count: int, active_count: int, project_ids: list<int>, created_at: ?string, updated_at: ?string}
     */
    protected function formatVisualAutomation(VisualAutomation $automation): array
    {
        return [
            'id' => $automation->id,
            'name' => $automation->name,
            'status' => $automation->status,
            'reentry' => $automation->reentry ?? VisualAutomationReentry::NEVER,
            'reentry_wait_days' => $automation->reentry_wait_days,
            'enrolled_count' => (int) ($automation->enrollments_count ?? $automation->enrollments()->distinct()->count('contact_id')),
            'active_count' => (int) ($automation->active_enrollments_count ?? $automation->enrollments()->where('status', 'active')->count()),
            'project_ids' => $automation->projects->pluck('id')->map(fn ($id): int => (int) $id)->values()->all(),
            'created_at' => $automation->created_at?->toIso8601String(),
            'updated_at' => $automation->updated_at?->toIso8601String(),
        ];
    }

    /**
     * The saved fields that a tool reads from its arguments. A missing field
     * keeps the value of the stored automation. A new automation without
     * `reentry` gets the default "never".
     *
     * @return array<string, mixed>
     */
    protected function visualAutomationInput(Request $request, ?VisualAutomation $automation = null): array
    {
        $input = [
            'name' => $request->get('name', $automation?->name),
            'workflow' => $request->get('workflow', $automation?->workflow),
            'reentry' => $request->get('reentry', $automation?->reentry),
            'reentry_wait_days' => $request->get('reentry_wait_days', $automation?->reentry_wait_days),
        ];

        if ($input['reentry'] === null) {
            unset($input['reentry']);
        }

        return $input;
    }

    /**
     * The save rules. They are the rules of the dashboard request.
     *
     * @return array<string, mixed>
     */
    protected function visualAutomationRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            ...VisualAutomationWorkflowValidator::rules(),
            ...VisualAutomationReentry::rules(),
        ];
    }

    /**
     * The attributes to save from the validated data.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    protected function visualAutomationDefinition(array $validated): array
    {
        return [
            'name' => $validated['name'],
            'workflow' => $validated['workflow'],
            ...VisualAutomationReentry::attributes($validated),
        ];
    }

    /**
     * Validate the input with the rules of the dashboard. On failure, return
     * an error that names the step of each problem, for example
     * "Step 3 (Delay): ...". On an update, the id of the automation stops a
     * step that starts its own automation.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>|Response
     */
    protected function validateVisualAutomation(
        User $user,
        array $input,
        VisualAutomationWorkflowValidator $workflowValidator,
        VisualAutomationStatusService $statusService,
        ?int $automationId = null,
    ): array|Response {
        $validator = Validator::make($input, $this->visualAutomationRules(), [
            ...VisualAutomationWorkflowValidator::messages(),
            ...VisualAutomationReentry::messages(),
        ]);

        $validator->after(fn (ValidatorContract $validator) => $workflowValidator->validate($validator, $input['workflow'] ?? null, $user->client_id, $automationId));

        if ($validator->fails()) {
            $problems = $statusService->describeProblems($validator->errors(), $input['workflow'] ?? null);

            return Response::error("No change was saved. Fix these problems, then call this tool again:\n- ".implode("\n- ", $problems));
        }

        return $this->visualAutomationDefinition($validator->validated());
    }

    /**
     * A list of goals or exit conditions. Each rule is a membership check.
     */
    private function visualAutomationRuleSchema(JsonSchema $schema): ArrayType
    {
        return $schema->array()->max(VisualAutomationGoalRules::MAX_RULES)->items($schema->object([
            'type' => $schema->string()->enum(VisualAutomationWorkflowCatalog::ruleTypes())->required(),
            'value' => $schema->integer()->description('The id of the tag, list, topic or sequence.')->required(),
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    protected function visualAutomationDefinitionSchema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()
                ->description('Name of the visual automation.'),
            'workflow' => $schema->object([
                'nodes' => $schema->array()
                    ->items($schema->object([
                        'id' => $schema->string()->description('A unique id of the step in this workflow, for example "trigger-1".')->required(),
                        'type' => $schema->string()->enum(VisualAutomationWorkflowCatalog::nodeTypes())->description('The node type.')->required(),
                        'position' => $schema->object([
                            'x' => $schema->number()->required(),
                            'y' => $schema->number()->required(),
                        ])->description('The place of the step on the dashboard canvas. Put each next step about 200 below the step before it.')->required(),
                        'data' => $schema->object()
                            ->description('The settings of the step. The keys depend on the node type: view-visual-automation-options lists them.'),
                    ]))
                    ->description('The steps. A workflow has 1 to '.VisualAutomationWorkflowValidator::MAX_TRIGGERS.' triggers. Each trigger is an entry point with its own path.'),
                'edges' => $schema->array()
                    ->items($schema->object([
                        'id' => $schema->string()->description('A unique id of the connection, for example "edge-1".')->required(),
                        'source' => $schema->string()->description('The id of the step before.')->required(),
                        'target' => $schema->string()->description('The id of the next step.')->required(),
                        'sourceHandle' => $schema->string()->enum(['yes', 'no'])
                            ->description('Only for a connection that starts at a condition: the "yes" or the "no" branch.'),
                    ]))
                    ->description('The connections between the steps. Send an empty array for a workflow with only a trigger.'),
                'goals' => $this->visualAutomationRuleSchema($schema)
                    ->description('Optional, up to '.VisualAutomationGoalRules::MAX_RULES.'. A contact that meets one goal leaves the automation as converted, also from a delay or a sequence wait.'),
                'exit_conditions' => $this->visualAutomationRuleSchema($schema)
                    ->description('Optional, up to '.VisualAutomationGoalRules::MAX_RULES.'. A contact that meets one exit condition leaves the automation. If a contact meets a goal and an exit condition, the goal wins.'),
            ])->description('The whole workflow graph. It replaces the stored workflow. Call view-visual-automation-options for the node types, their settings and the record ids.'),
            'reentry' => $schema->string()->enum(VisualAutomationReentry::MODES)
                ->description('Can a contact enter the automation again? "never" (the default): one time only. "after_exit": again after the earlier run ends. If you do not send it, the stored setting stays.'),
            'reentry_wait_days' => $schema->integer()->min(0)->max(VisualAutomationReentry::MAX_WAIT_DAYS)
                ->description('Only for "after_exit": the minimum number of days since the earlier run ended, from 0 to '.VisualAutomationReentry::MAX_WAIT_DAYS.'. 0 or null means at once. A save of "never" clears it.'),
        ];
    }
}

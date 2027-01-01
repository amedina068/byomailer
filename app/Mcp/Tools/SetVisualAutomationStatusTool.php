<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ConfirmsLiveEdits;
use App\Mcp\Concerns\HandlesVisualAutomations;
use App\Models\Sequence;
use App\Models\VisualAutomation;
use App\Services\VisualAutomationStatusService;
use App\Support\VisualAutomationWorkflowCatalog;
use App\Support\VisualAutomationWorkflowValidator;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('Switch a visual automation on (status "live") or off (status "draft"). This affects real contacts, so the first call only returns a preview: the change, the contacts in the automation now, the sequences that it adds contacts to, and warnings. Nothing is saved. Show the preview to the user, and after the user confirms, call the tool again with the same arguments and confirm_live set to true. Never set confirm_live without that confirmation. The dashboard runs the same activation check: a valid workflow, a step after the trigger, and live sequences in each "add_sequence" step. If the check fails, the error lists each problem. A live automation enrolls the contacts that match its trigger from now on. A paused automation enrolls no contact, and the contacts in it wait at their step until it goes live again. Find ids with list-visual-automations.')]
class SetVisualAutomationStatusTool extends Tool
{
    use ConfirmsLiveEdits;
    use HandlesVisualAutomations;

    protected string $name = 'set-visual-automation-status';

    public function __construct(private readonly VisualAutomationStatusService $statusService) {}

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'visual_automation_id' => ['required', 'integer'],
            'status' => ['required', Rule::in([VisualAutomation::STATUS_DRAFT, VisualAutomation::STATUS_LIVE])],
            ...$this->confirmLiveValidationRules(),
        ]);

        /** @var VisualAutomation|null $automation */
        $automation = $this->visualAutomationQuery()->find($validated['visual_automation_id']);

        if ($automation === null) {
            return $this->visualAutomationNotFound($validated['visual_automation_id']);
        }

        $status = (string) $validated['status'];
        $activate = $status === VisualAutomation::STATUS_LIVE;

        if ($status === $automation->status) {
            return Response::structured([
                ...$this->formatVisualAutomation($automation),
                'applied' => false,
                'message' => "Visual automation #{$automation->id} is already {$status}. Nothing changed.",
            ]);
        }

        if ($activate) {
            $problems = $this->statusService->activationProblems($automation);

            if ($problems !== []) {
                return $this->activationRefusal($automation, $problems);
            }
        }

        if (! $this->confirmsLive($validated)) {
            $current = $this->formatVisualAutomation($automation);

            return $this->statusChangePreview([
                ...$current,
                'change' => $activate ? 'activate' : 'pause',
                'new_status' => $status,
                'target_sequences' => $this->targetSequences($automation),
                'effects' => $this->effects($current['active_count'], $activate),
                'warnings' => $this->warnings($automation, $current['active_count'], $activate),
            ]);
        }

        try {
            $this->statusService->setStatus($automation, $status);
        } catch (ValidationException $exception) {
            return $this->activationRefusal($automation, $exception->validator->errors()->all());
        }

        /** @var VisualAutomation $updated */
        $updated = $this->visualAutomationQuery()->findOrFail($automation->id);

        return Response::structured([
            ...$this->formatVisualAutomation($updated),
            'applied' => true,
            'message' => "Visual automation #{$updated->id} ".($activate ? 'activated' : 'paused').'.',
        ]);
    }

    /**
     * @param  list<string>  $problems
     */
    private function activationRefusal(VisualAutomation $automation, array $problems): Response
    {
        return Response::error("Visual automation #{$automation->id} cannot go live. Nothing was saved. Fix these problems with update-visual-automation, or activate the sequences with set-sequence-status:\n- ".implode("\n- ", $problems));
    }

    /**
     * @return list<string>
     */
    private function effects(int $active, bool $activate): array
    {
        if ($activate) {
            return [
                'The automation enrolls each contact that matches the trigger from now on. Contacts who matched before are not enrolled.',
                "{$active} contacts are in the automation now. They continue from their current step.",
            ];
        }

        return [
            'The automation enrolls no new contact. Contacts who match the trigger while it is paused are not enrolled later.',
            "{$active} contacts are in the automation now. They wait at their current step until the automation goes live again.",
        ];
    }

    /**
     * @return list<string>
     */
    private function warnings(VisualAutomation $automation, int $active, bool $activate): array
    {
        $warnings = [];
        $trigger = $automation->triggerNode();
        $record = VisualAutomationWorkflowCatalog::recordOf(VisualAutomationWorkflowValidator::kindOf($trigger ?? []));

        if ($activate && $record !== null && data_get($trigger, 'data.value') === null) {
            $warnings[] = "The trigger names no {$record}, so each {$record} starts the automation.";
        }

        if ($activate && $active > 0) {
            $warnings[] = 'A delay that ended while the automation was paused continues at once.';
        }

        return $warnings;
    }

    /**
     * @return list<array{id: int, name: string, status: string}>
     */
    private function targetSequences(VisualAutomation $automation): array
    {
        $sequenceIds = $this->statusService->sequenceIds($automation);

        if ($sequenceIds === []) {
            return [];
        }

        return Sequence::query()
            ->whereIn('id', $sequenceIds)
            ->get(['id', 'name', 'status'])
            ->map(fn (Sequence $sequence): array => [
                'id' => $sequence->id,
                'name' => $sequence->name,
                'status' => $sequence->status->value,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'visual_automation_id' => $schema->integer()
                ->description('Id of the visual automation. Use list-visual-automations to discover ids.')
                ->required(),
            'status' => $schema->string()
                ->enum([VisualAutomation::STATUS_DRAFT, VisualAutomation::STATUS_LIVE])
                ->description('"live" switches the automation on. "draft" pauses it.')
                ->required(),
            ...$this->confirmLiveSchema($schema),
        ];
    }
}

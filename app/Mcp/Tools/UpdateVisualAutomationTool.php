<?php

namespace App\Mcp\Tools;

use App\Actions\UpdateVisualAutomation;
use App\Mcp\Concerns\HandlesVisualAutomations;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Services\VisualAutomationStatusService;
use App\Support\VisualAutomationWorkflowValidator;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('Change the name, the workflow or the re-entry setting of a draft visual automation of the authenticated account. Only the fields you pass change. A passed workflow replaces the whole stored workflow, so start from the "workflow" of visual-automation-details. A live automation cannot be changed, because the engine runs its workflow now: pause it first with set-visual-automation-status (status "draft"), change it, then switch it on again. The save runs the same checks as the dashboard. If a check fails, nothing is saved and the error names each step with a problem. Returns the updated automation.')]
class UpdateVisualAutomationTool extends Tool
{
    use HandlesVisualAutomations;

    protected string $name = 'update-visual-automation';

    public function __construct(
        private readonly VisualAutomationWorkflowValidator $workflowValidator,
        private readonly VisualAutomationStatusService $statusService,
    ) {}

    public function handle(Request $request, UpdateVisualAutomation $updateVisualAutomation): Response|ResponseFactory
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'visual_automation_id' => ['required', 'integer'],
        ]);

        /** @var VisualAutomation|null $automation */
        $automation = VisualAutomation::query()->find($validated['visual_automation_id']);

        if ($automation === null) {
            return $this->visualAutomationNotFound($validated['visual_automation_id']);
        }

        if ($automation->status === VisualAutomation::STATUS_LIVE) {
            return $this->liveRefusal($automation);
        }

        $data = $this->validateVisualAutomation($user, $this->visualAutomationInput($request, $automation), $this->workflowValidator, $this->statusService, $automation->id);

        if ($data instanceof Response) {
            return $data;
        }

        try {
            $updateVisualAutomation->handle($automation, $data);
        } catch (ValidationException) {
            return $this->liveRefusal($automation);
        }

        /** @var VisualAutomation $updated */
        $updated = $this->visualAutomationQuery()->findOrFail($automation->id);

        return Response::structured([
            ...$this->formatVisualAutomation($updated),
            'workflow' => $updated->workflow,
            'message' => "Draft visual automation #{$updated->id} updated.",
        ]);
    }

    private function liveRefusal(VisualAutomation $automation): Response
    {
        return Response::error(UpdateVisualAutomation::LIVE_MESSAGE." Visual automation #{$automation->id} runs on contacts now, so no change was saved. Ask the user to confirm a pause, call set-visual-automation-status with status \"draft\", then call this tool again.");
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'visual_automation_id' => $schema->integer()
                ->description('Id of the visual automation to update. Use list-visual-automations to discover ids.')
                ->required(),
            ...$this->visualAutomationDefinitionSchema($schema),
        ];
    }
}

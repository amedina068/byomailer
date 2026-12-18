<?php

namespace App\Mcp\Tools;

use App\Actions\CreateVisualAutomation;
use App\Mcp\Concerns\HandlesVisualAutomations;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Services\VisualAutomationStatusService;
use App\Support\VisualAutomationWorkflowValidator;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('Create a visual automation for the authenticated account: a workflow graph that starts with 1 to 5 triggers and continues with actions, delays and yes/no conditions. Set reentry to let a contact enter again after it leaves. It is always saved as a draft, so it enrolls no contact. The save runs the same checks as the dashboard. If a check fails, nothing is saved and the error names each step with a problem. Call view-visual-automation-options first for the node types, their settings and the record ids. Switch it on with set-visual-automation-status after the user confirms. Returns the new automation.')]
class CreateVisualAutomationTool extends Tool
{
    use HandlesVisualAutomations;

    protected string $name = 'create-visual-automation';

    public function __construct(
        private readonly VisualAutomationWorkflowValidator $workflowValidator,
        private readonly VisualAutomationStatusService $statusService,
    ) {}

    public function handle(Request $request, CreateVisualAutomation $createVisualAutomation): Response|ResponseFactory
    {
        /** @var User $user */
        $user = $request->user();

        $data = $this->validateVisualAutomation($user, $this->visualAutomationInput($request), $this->workflowValidator, $this->statusService);

        if ($data instanceof Response) {
            return $data;
        }

        $automation = $createVisualAutomation->handle($user, $data);

        /** @var VisualAutomation $created */
        $created = $this->visualAutomationQuery()->findOrFail($automation->id);

        return Response::structured([
            ...$this->formatVisualAutomation($created),
            'workflow' => $created->workflow,
            'message' => "Draft visual automation #{$created->id} created. Switch it on with set-visual-automation-status after the user confirms.",
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        $fields = $this->visualAutomationDefinitionSchema($schema);

        $fields['name']->required();
        $fields['workflow']->required();

        return $fields;
    }
}

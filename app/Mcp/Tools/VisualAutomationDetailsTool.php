<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\HandlesVisualAutomations;
use App\Models\VisualAutomation;
use App\Support\VisualAutomationNodeSummary;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Show one visual automation of the authenticated account: its name, status, counts and the whole workflow graph. "steps" describes each node in plain words, with the record name of each tag, list, topic or sequence id (null when the record no longer exists), the next steps, and contacts_now: the number of contacts that wait at the node now. Send "workflow" back to update-visual-automation after you change it. Find ids with list-visual-automations.')]
class VisualAutomationDetailsTool extends Tool
{
    use HandlesVisualAutomations;

    protected string $name = 'visual-automation-details';

    public function handle(Request $request, VisualAutomationNodeSummary $nodeSummary): Response|ResponseFactory
    {
        $validated = $request->validate([
            'visual_automation_id' => ['required', 'integer'],
        ]);

        /** @var VisualAutomation|null $automation */
        $automation = $this->visualAutomationQuery()->find($validated['visual_automation_id']);

        if ($automation === null) {
            return $this->visualAutomationNotFound($validated['visual_automation_id']);
        }

        $steps = $nodeSummary->describe($automation);

        return Response::structured([
            ...$this->formatVisualAutomation($automation),
            'steps' => $steps,
            'contacts_now' => array_sum(array_column($steps, 'contacts_now')),
            'workflow' => $automation->workflow ?? ['nodes' => [], 'edges' => []],
        ]);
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
        ];
    }
}

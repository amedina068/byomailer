<?php

namespace App\Mcp\Tools;

use App\Http\Resources\VisualAutomationEmailResource;
use App\Mcp\Concerns\HandlesVisualAutomations;
use App\Models\VisualAutomation;
use App\Services\VisualAutomationEmailStats;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request as HttpRequest;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Show the send_email steps of one visual automation of the authenticated account. "steps" has one row for each send_email step, in workflow order, with the email id, the subject and the numbers: sent, delivered, opened, clicked, bounced, unsubscribed and failed. Each number counts distinct contacts. "emails" has the content and the sender of each email. Change an email with save-visual-automation-email.')]
class VisualAutomationEmailsTool extends Tool
{
    use HandlesVisualAutomations;

    protected string $name = 'visual-automation-emails';

    public function handle(Request $request, VisualAutomationEmailStats $emailStats): Response|ResponseFactory
    {
        $validated = $request->validate([
            'visual_automation_id' => ['required', 'integer'],
        ]);

        /** @var VisualAutomation|null $automation */
        $automation = VisualAutomation::query()->find($validated['visual_automation_id']);

        if ($automation === null) {
            return $this->visualAutomationNotFound($validated['visual_automation_id']);
        }

        $stats = $emailStats->forAutomation($automation);
        $emails = $automation->emails()
            ->with('message.emailIdentity')
            ->orderBy('id')
            ->get()
            ->map(fn ($email): array => VisualAutomationEmailResource::make($email)->withStats($stats)->resolve(new HttpRequest))
            ->all();

        return Response::structured([
            'visual_automation_id' => $automation->id,
            'status' => $automation->status,
            'steps' => $emailStats->nodeReport($automation),
            'emails' => $emails,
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

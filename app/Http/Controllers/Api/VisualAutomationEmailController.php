<?php

namespace App\Http\Controllers\Api;

use App\Actions\SaveVisualAutomationEmail;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\SaveVisualAutomationEmailRequest;
use App\Http\Resources\VisualAutomationEmailResource;
use App\Models\VisualAutomation;
use App\Services\VisualAutomationEmailStats;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

#[Group('Visual automations', 'A visual automation is a workflow graph: 1 to 5 triggers, then actions, delays and yes or no conditions. The re-entry setting decides if a contact can enter it again. A new automation is a draft. A live automation cannot be changed. Pause it first with the status endpoint.', weight: 13)]
class VisualAutomationEmailController extends Controller
{
    /**
     * List the emails of a visual automation.
     *
     * Returns the email of each `send_email` step, with its content, its
     * sender and its numbers. Each number counts distinct contacts: `sent`,
     * `delivered`, `opened`, `clicked`, `bounced`, `unsubscribed` and
     * `failed`. A contact that entered the automation again counts one time.
     */
    public function index(Request $request, int $visualAutomationId, VisualAutomationEmailStats $emailStats): AnonymousResourceCollection
    {
        $automation = VisualAutomation::query()->findOrFail($visualAutomationId);
        $stats = $emailStats->forAutomation($automation);

        $emails = $automation->emails()
            ->with('message.emailIdentity')
            ->orderBy('id')
            ->get()
            ->map(fn ($email): VisualAutomationEmailResource => VisualAutomationEmailResource::make($email)->withStats($stats));

        return VisualAutomationEmailResource::collection($emails);
    }

    /**
     * Create or update the email of a step.
     *
     * Saves the email of the `send_email` step `nodeId`. The step does not
     * have to be in the saved workflow yet. Send `html_content` or
     * `markdown_content`, not both. A field that you do not send keeps its
     * value. Then put the returned `id` in the `value` of the step and save
     * the workflow. The response is 201 for a new email and 200 for a
     * changed email. A live automation cannot be changed: the response is
     * 422. Before the automation goes live, the email needs a subject,
     * content and a verified sender.
     */
    public function update(SaveVisualAutomationEmailRequest $request, int $visualAutomationId, string $nodeId, SaveVisualAutomationEmail $saveEmail, VisualAutomationEmailStats $emailStats): JsonResponse
    {
        abort_if(strlen($nodeId) > SaveVisualAutomationEmail::MAX_NODE_ID_LENGTH, 404);

        $automation = VisualAutomation::query()->findOrFail($visualAutomationId);
        $email = $saveEmail->handle($request->user(), $automation, $nodeId, $request->changes());

        return VisualAutomationEmailResource::make($email)
            ->withStats($emailStats->forAutomation($automation))
            ->response();
    }
}

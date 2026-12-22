<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateVisualAutomationStatusRequest;
use App\Http\Resources\VisualAutomationResource;
use App\Models\VisualAutomation;
use App\Services\VisualAutomationStatusService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;

#[Group('Visual automations', 'A visual automation is a workflow graph: one trigger, then actions, delays and yes or no conditions. A new automation is a draft. A live automation cannot be changed. Pause it first with the status endpoint.', weight: 13)]
class VisualAutomationStatusController extends Controller
{
    /**
     * Change the status of a visual automation.
     *
     * Set `status` to `live` to switch the automation on, or to `draft` to
     * pause it. Before the automation goes live, the stored workflow gets the
     * same checks as in the dashboard: the save rules, a step after the
     * trigger, and a live sequence in each `add_sequence` step. If a check
     * fails, the response is 422 and `errors.status` lists the problems. A
     * live automation enrolls the contacts that match its trigger from now
     * on. A paused automation enrolls no contact, and the contacts in it wait
     * at their step until it goes live again.
     */
    public function __invoke(UpdateVisualAutomationStatusRequest $request, int $visualAutomationId, VisualAutomationStatusService $statusService): JsonResponse
    {
        $automation = VisualAutomation::query()->findOrFail($visualAutomationId);

        $statusService->setStatus($automation, $request->validated('status'));

        $updated = VisualAutomation::query()->withEnrollmentCounts()->findOrFail($automation->id);

        return VisualAutomationResource::make($updated)->response();
    }
}

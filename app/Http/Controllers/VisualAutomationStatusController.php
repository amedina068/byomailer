<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateVisualAutomationStatusRequest;
use App\Models\VisualAutomation;
use App\Services\VisualAutomationStatusService;
use Illuminate\Http\RedirectResponse;

class VisualAutomationStatusController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(UpdateVisualAutomationStatusRequest $request, $visualAutomationId, VisualAutomationStatusService $statusService): RedirectResponse
    {
        $automation = VisualAutomation::query()
            ->findOrFail($visualAutomationId);

        $statusService->setStatus($automation, $request->validated('status'));

        return back();
    }
}

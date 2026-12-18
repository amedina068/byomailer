<?php

namespace App\Http\Controllers;

use App\Actions\SaveVisualAutomationEmail;
use App\Http\Requests\SaveVisualAutomationEmailRequest;
use App\Models\VisualAutomation;
use Illuminate\Http\RedirectResponse;

class VisualAutomationEmailController extends Controller
{
    /**
     * Create or change the email of a send_email node. The builder then puts
     * the id of the email in the node and saves the workflow.
     */
    public function update(SaveVisualAutomationEmailRequest $request, int $visualAutomationId, string $nodeId, SaveVisualAutomationEmail $saveEmail): RedirectResponse
    {
        abort_if(strlen($nodeId) > SaveVisualAutomationEmail::MAX_NODE_ID_LENGTH, 404);

        $automation = VisualAutomation::query()->findOrFail($visualAutomationId);

        $saveEmail->handle($request->user(), $automation, $nodeId, $request->changes());

        return back()->with('success', 'Email saved.');
    }
}

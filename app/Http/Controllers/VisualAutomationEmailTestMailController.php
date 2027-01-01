<?php

namespace App\Http\Controllers;

use App\Actions\SendVisualAutomationEmailTestMail;
use App\Exceptions\TestMailException;
use App\Models\VisualAutomationEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class VisualAutomationEmailTestMailController extends Controller
{
    public function __construct(private readonly SendVisualAutomationEmailTestMail $sender) {}

    public function __invoke(Request $request, int $visualAutomationId, string $nodeId): RedirectResponse
    {
        $user = $request->user();

        $email = VisualAutomationEmail::query()
            ->where('visual_automation_id', $visualAutomationId)
            ->where('node_id', $nodeId)
            ->firstOrFail();

        try {
            $contactMail = $this->sender->handle($user, $email);
        } catch (TestMailException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $this->sender->sentText($contactMail, $user->email));
    }
}

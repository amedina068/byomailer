<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Hides the setup guide for the signed-in user only. Teammates keep their own
 * choice.
 */
class HideSetupGuideController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $request->user()->update(['setup_guide_hidden_at' => now()]);

        return back()->with('success', 'Setup guide hidden. To open it again, use the menu under your name.');
    }
}

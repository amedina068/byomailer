<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Shows the setup guide again for the signed-in user only.
 */
class ShowSetupGuideController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $request->user()->update(['setup_guide_hidden_at' => null]);

        return back();
    }
}

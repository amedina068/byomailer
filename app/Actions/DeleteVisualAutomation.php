<?php

namespace App\Actions;

use App\Models\VisualAutomation;
use App\Support\AudienceUsage;
use Illuminate\Validation\ValidationException;

class DeleteVisualAutomation
{
    /**
     * Delete the automation. An automation that another automation starts
     * is refused, because that start_automation step points to nothing.
     *
     * @throws ValidationException
     */
    public function handle(VisualAutomation $automation): void
    {
        $usage = AudienceUsage::ofVisualAutomation($automation);

        if (AudienceUsage::isInUse($usage)) {
            throw ValidationException::withMessages([
                'automation' => 'These items use the automation: '.AudienceUsage::describe($usage).'. Remove the automation from them, then delete the automation.',
            ]);
        }

        $automation->delete();
    }
}

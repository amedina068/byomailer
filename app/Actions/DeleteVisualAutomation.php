<?php

namespace App\Actions;

use App\Models\VisualAutomation;
use App\Support\AudienceUsage;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DeleteVisualAutomation
{
    /**
     * Delete the automation and its project assignments. The foreign keys
     * delete its enrollments and their steps, so the contacts in it stop at
     * their current step. An automation that another automation starts is
     * refused, because that start_automation step then points to nothing.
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

        DB::transaction(fn () => $automation->delete());
    }
}

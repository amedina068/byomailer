<?php

namespace App\Actions;

use App\Models\Message;
use App\Models\VisualAutomation;
use App\Models\VisualAutomationEmail;
use App\Support\AudienceUsage;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DeleteVisualAutomation
{
    /**
     * Delete the automation, its project assignments and the messages of its
     * emails. The foreign keys delete its emails, its enrollments and their
     * steps, so the contacts in it stop at their current step. An automation that another automation starts is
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

        DB::transaction(function () use ($automation): void {
            Message::query()
                ->where('messageable_type', VisualAutomationEmail::class)
                ->whereIn('messageable_id', $automation->emails()->select('id'))
                ->delete();

            $automation->delete();
        });
    }
}

<?php

namespace App\Actions;

use App\Models\VisualAutomation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UpdateVisualAutomation
{
    public const LIVE_MESSAGE = 'This automation is live. Pause it before you change it.';

    /**
     * Save a new name, workflow and re-entry setting of the automation.
     *
     * The automation row is locked, and the status is read again. A live
     * automation is not changed, because the engine runs its workflow now.
     * The activation locks the same row, so the automation cannot go live
     * between this check and the write.
     *
     * @param  array{name: string, workflow: array<string, mixed>, reentry?: string, reentry_wait_days?: int|null}  $definition
     *
     * @throws ValidationException
     */
    public function handle(VisualAutomation $automation, array $definition): VisualAutomation
    {
        $locked = DB::transaction(function () use ($automation, $definition): VisualAutomation {
            $locked = VisualAutomation::query()->lockForUpdate()->findOrFail($automation->id);

            if ($locked->status === VisualAutomation::STATUS_LIVE) {
                throw ValidationException::withMessages(['workflow' => self::LIVE_MESSAGE]);
            }

            $locked->update($definition);

            return $locked;
        });

        $automation->setRawAttributes($locked->getAttributes(), true);

        return $automation;
    }
}

<?php

namespace App\Listeners\Concerns;

use App\Models\Contact;
use App\Models\VisualAutomation;
use App\Services\VisualAutomationEngine;
use Throwable;

/**
 * Enrolls a contact in the live visual automations of its client whose
 * trigger matches. The listeners run on a queue, so the query sets the
 * client itself.
 */
trait EnrollsVisualAutomations
{
    public function __construct(private VisualAutomationEngine $engine) {}

    public function viaQueue(): string
    {
        return 'automations';
    }

    /**
     * @param  array<int, int>  $ids
     */
    protected function enroll(Contact $contact, string $triggerType, array $ids): void
    {
        if ($ids === []) {
            return;
        }

        VisualAutomation::withoutGlobalScopes()
            ->where('client_id', $contact->client_id)
            ->live()
            ->get()
            ->filter(fn (VisualAutomation $automation): bool => $automation->isTriggeredBy($triggerType, $ids))
            ->each(fn (VisualAutomation $automation) => $this->enrollIn($automation, $contact));
    }

    /**
     * One broken workflow must not stop the enrollment in the other automations.
     * Report the error and continue with the next automation.
     */
    private function enrollIn(VisualAutomation $automation, Contact $contact): void
    {
        try {
            $this->engine->enroll($automation, $contact);
        } catch (Throwable $e) {
            report($e);
        }
    }
}

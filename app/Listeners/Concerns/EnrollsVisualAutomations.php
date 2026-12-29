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
    public int $timeout = 60;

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

        $this->enrollThroughMatchingTrigger($contact, $triggerType, $ids);
    }

    /**
     * Enroll the contact through the first trigger of each automation that
     * matches. When two triggers of one automation match, the contact
     * enrolls one time.
     *
     * @param  array<int, int|string>  $values
     */
    protected function enrollThroughMatchingTrigger(Contact $contact, string $triggerType, array $values = []): void
    {
        VisualAutomation::withoutGlobalScopes()
            ->where('client_id', $contact->client_id)
            ->live()
            ->get()
            ->each(function (VisualAutomation $automation) use ($contact, $triggerType, $values): void {
                $trigger = $automation->matchingTrigger($triggerType, $values);

                if ($trigger !== null) {
                    $this->enrollIn($automation, $contact, $trigger);
                }
            });
    }

    /**
     * One broken workflow must not stop the enrollment in the other automations.
     * Report the error and continue with the next automation.
     *
     * @param  array<string, mixed>  $trigger
     */
    private function enrollIn(VisualAutomation $automation, Contact $contact, array $trigger): void
    {
        try {
            $this->engine->enroll($automation, $contact, $trigger);
        } catch (Throwable $e) {
            report($e);
        }
    }
}

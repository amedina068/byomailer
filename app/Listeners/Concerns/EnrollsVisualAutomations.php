<?php

namespace App\Listeners\Concerns;

use App\Events\ContactAttributesChanged;
use App\Events\ContactClickedLink;
use App\Events\ContactListsSynced;
use App\Events\ContactResubscribed;
use App\Events\ContactSequenceFinished;
use App\Events\ContactSequencesSynced;
use App\Events\ContactSubscribed;
use App\Events\ContactTagsSynced;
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
     * Queue no job when the client has no live visual automation. The query
     * runs for each event and has no cache, so an automation gets each event
     * that comes after its activation.
     */
    public function shouldQueue(
        ContactAttributesChanged|ContactClickedLink|ContactListsSynced|ContactResubscribed|ContactSequenceFinished|ContactSequencesSynced|ContactSubscribed|ContactTagsSynced $event,
    ): bool {
        return VisualAutomation::withoutGlobalScopes()
            ->where('client_id', $event->contact->client_id)
            ->live()
            ->exists();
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

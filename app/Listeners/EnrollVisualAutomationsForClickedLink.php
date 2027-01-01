<?php

namespace App\Listeners;

use App\Events\ContactClickedLink;
use App\Listeners\Concerns\EnrollsVisualAutomations;
use App\Support\Tenant;
use App\Support\VisualAutomationLinkTriggerRules;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Enrolls the contact through the "link clicked" triggers that name the
 * clicked link. The re-entry setting of each automation decides if a second
 * click starts the workflow again. The listener sets the tenant of the
 * contact itself, the same as RunAutomationsForClickedLink.
 */
class EnrollVisualAutomationsForClickedLink implements ShouldQueue
{
    use EnrollsVisualAutomations;

    public function handle(ContactClickedLink $event): void
    {
        Tenant::run($event->contact->client_id, fn () => $this->enrollThroughMatchingTrigger(
            $event->contact,
            VisualAutomationLinkTriggerRules::KIND,
            [$event->linkName],
        ));
    }
}

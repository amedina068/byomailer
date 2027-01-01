<?php

namespace App\Listeners;

use App\Events\ContactSequenceFinished;
use App\Models\VisualAutomationEnrollment;
use App\Services\VisualAutomationEngine;
use App\Support\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;

class AdvanceVisualAutomationOnSequenceFinished implements ShouldQueue
{
    public int $timeout = 60;

    public function __construct(private VisualAutomationEngine $engine) {}

    public function viaQueue(): string
    {
        return 'automations';
    }

    /**
     * Only a step of an active enrollment can wait for the sequence. The query
     * does not read the status of the automation, because the job also has
     * work for a paused automation: the poll must read the step again at once
     * after the next activation.
     */
    public function shouldQueue(ContactSequenceFinished $event): bool
    {
        return VisualAutomationEnrollment::query()
            ->where('contact_id', $event->contact->id)
            ->where('status', 'active')
            ->exists();
    }

    /**
     * The queued job has a tenant only when the dispatcher had one, so the
     * listener sets the client of the contact itself.
     */
    public function handle(ContactSequenceFinished $event): void
    {
        Tenant::run(
            $event->contact->client_id,
            fn () => $this->engine->advanceWaitingSequenceSteps($event->contact, $event->sequence),
        );
    }
}

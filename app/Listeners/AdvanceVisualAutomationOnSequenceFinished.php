<?php

namespace App\Listeners;

use App\Events\ContactSequenceFinished;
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

<?php

namespace App\Listeners;

use App\Events\ContactResubscribed;
use App\Listeners\Concerns\EnrollsVisualAutomations;
use Illuminate\Contracts\Queue\ShouldQueue;

class EnrollVisualAutomationsForResubscribedContact implements ShouldQueue
{
    use EnrollsVisualAutomations;

    public function handle(ContactResubscribed $event): void
    {
        $this->enrollThroughMatchingTrigger($event->contact, 'contact_resubscribed');
    }
}

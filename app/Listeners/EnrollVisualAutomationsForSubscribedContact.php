<?php

namespace App\Listeners;

use App\Events\ContactSubscribed;
use App\Listeners\Concerns\EnrollsVisualAutomations;
use Illuminate\Contracts\Queue\ShouldQueue;

class EnrollVisualAutomationsForSubscribedContact implements ShouldQueue
{
    use EnrollsVisualAutomations;

    public function handle(ContactSubscribed $event): void
    {
        $this->enrollThroughMatchingTrigger($event->contact, 'contact_subscribed');
    }
}

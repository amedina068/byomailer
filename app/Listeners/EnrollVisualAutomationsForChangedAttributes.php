<?php

namespace App\Listeners;

use App\Events\ContactAttributesChanged;
use App\Listeners\Concerns\EnrollsVisualAutomations;
use Illuminate\Contracts\Queue\ShouldQueue;

class EnrollVisualAutomationsForChangedAttributes implements ShouldQueue
{
    use EnrollsVisualAutomations;

    public function handle(ContactAttributesChanged $event): void
    {
        $keys = array_map('strval', array_keys($event->changes));

        if ($keys === []) {
            return;
        }

        $this->enrollThroughMatchingTrigger($event->contact, 'attribute_changed', $keys);
    }
}

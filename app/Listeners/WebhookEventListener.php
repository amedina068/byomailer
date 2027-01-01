<?php

namespace App\Listeners;

use App\Events\Contracts\WebhookEventContract;
use App\Models\WebhookEndpoint;
use App\Services\WebhookDispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;

class WebhookEventListener implements ShouldQueue
{
    public string $queue = 'webhooks';

    public int $tries = 5;

    public int $timeout = 30;

    public function __construct(private WebhookDispatcher $dispatcher) {}

    /**
     * Queue no job when the client has no active endpoint. The query runs for
     * each event and has no cache, so an endpoint gets each event that comes
     * after its activation. The dispatcher reads the event list of each endpoint.
     */
    public function shouldQueue(WebhookEventContract $event): bool
    {
        return WebhookEndpoint::withoutGlobalScopes()
            ->where('client_id', $event->clientId())
            ->where('active', true)
            ->exists();
    }

    public function handle(WebhookEventContract $event): void
    {
        $this->dispatcher->dispatch(
            $event->webhookEvent(),
            $event->clientId(),
            $event->toWebhookPayload(),
        );
    }
}

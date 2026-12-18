<?php

namespace App\Jobs;

use App\Exceptions\SsrfException;
use App\Services\SsrfGuard;
use App\Support\Webhooks\VisualAutomationWebhookSecret;
use App\Support\Webhooks\WebhookSignature;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends the JSON body of a webhook action of a visual automation. The step
 * of the action is complete before this job runs, so a failure never stops
 * the workflow. A failure is logged with a fixed reason, not with the text
 * of the exception, because that text can quote contact data.
 */
class SendVisualAutomationWebhookJob implements ShouldQueue
{
    use Queueable;

    public const EVENT = 'visual_automation.webhook';

    public int $tries = 3;

    /**
     * @var array<int, int>
     */
    public array $backoff = [60, 300];

    /**
     * The HTTP timeout (config `webhooks.timeout_seconds`) stays below this
     * limit, so that the HTTP error reaches the queue before the worker stops.
     */
    public int $timeout = 30;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public int $visualAutomationId,
        public string $nodeId,
        public int $contactId,
        public string $url,
        public array $payload,
        public string $deliveryId,
    ) {
        $this->onQueue('webhooks');
        $this->afterCommit();
    }

    /**
     * Check the address again before each attempt, because DNS can change
     * after the save. A blocked address gets no retry. A status that is not
     * 2xx, a redirect included, throws, so the queue tries again.
     */
    public function handle(SsrfGuard $ssrfGuard): void
    {
        try {
            $curlOptions = $ssrfGuard->pinnedCurlOptions($this->url);
        } catch (SsrfException) {
            $this->logFailure('blocked_address');

            return;
        }

        $body = (string) json_encode($this->payload, JSON_UNESCAPED_SLASHES);
        $timestamp = (string) now()->timestamp;
        $secret = VisualAutomationWebhookSecret::for($this->visualAutomationId);

        $response = Http::withoutRedirecting()
            ->timeout((int) config('webhooks.timeout_seconds'))
            ->withOptions(['curl' => $curlOptions])
            ->withHeaders([
                'User-Agent' => 'BYOMailer-Webhook/1.0',
                'X-Byomailer-Event' => self::EVENT,
                'X-Byomailer-Delivery' => $this->deliveryId,
                'X-Byomailer-Timestamp' => $timestamp,
                WebhookSignature::HEADER => WebhookSignature::sign($timestamp, $body, $secret),
            ])
            ->withBody($body, 'application/json')
            ->post($this->url);

        if (! $response->successful()) {
            throw new RequestException($response);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $status = $exception instanceof RequestException ? $exception->response->status() : null;

        $this->logFailure(self::failureReason($exception), $status);
    }

    /**
     * A fixed name for the cause of a failure.
     */
    public static function failureReason(?Throwable $exception): string
    {
        return match (true) {
            $exception instanceof RequestException => 'http_status',
            $exception instanceof ConnectionException && str_contains(strtolower($exception->getMessage()), 'timed out') => 'timeout',
            $exception instanceof ConnectionException => 'connection_failed',
            default => 'unexpected_error',
        };
    }

    private function logFailure(string $reason, ?int $status = null): void
    {
        Log::warning('A visual automation webhook was not delivered.', array_filter([
            'visual_automation_id' => $this->visualAutomationId,
            'node_id' => $this->nodeId,
            'contact_id' => $this->contactId,
            'delivery_id' => $this->deliveryId,
            'reason' => $reason,
            'status' => $status,
        ], fn (mixed $value): bool => $value !== null));
    }
}

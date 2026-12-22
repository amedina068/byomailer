<?php

namespace Tests\Feature\Webhooks;

use App\Jobs\SendVisualAutomationWebhookJob;
use App\Models\Contact;
use App\Models\Tag;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Services\SsrfGuard;
use App\Services\VisualAutomationEngine;
use App\Support\Webhooks\VisualAutomationWebhookSecret;
use App\Support\Webhooks\WebhookSignature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/**
 * The delivery of the webhook action of a visual automation.
 */
class SendVisualAutomationWebhookJobTest extends TestCase
{
    use RefreshDatabase;

    private string $resolvedIp = '93.184.216.34';

    protected function setUp(): void
    {
        parent::setUp();

        $guard = new SsrfGuard;
        $guard->setDnsResolver(fn (string $host): string => $this->resolvedIp);
        $this->app->instance(SsrfGuard::class, $guard);
    }

    private function job(string $url = 'https://hooks.example.com/in'): SendVisualAutomationWebhookJob
    {
        return new SendVisualAutomationWebhookJob(
            visualAutomationId: 42,
            nodeId: 'action-1',
            contactId: 5,
            url: $url,
            payload: ['event' => SendVisualAutomationWebhookJob::EVENT, 'contact' => ['id' => 1]],
            deliveryId: 'delivery-uuid',
        );
    }

    private function runJob(SendVisualAutomationWebhookJob $job): void
    {
        $job->handle(app(SsrfGuard::class));
    }

    public function test_the_job_retries_with_a_timeout_on_the_webhooks_queue(): void
    {
        $job = $this->job();

        $this->assertSame('webhooks', $job->queue);
        $this->assertSame(3, $job->tries);
        $this->assertSame([60, 300], $job->backoff);
        $this->assertSame(30, $job->timeout);
    }

    public function test_it_posts_the_signed_json_body(): void
    {
        $this->travelTo(now());
        Http::fake(['*' => Http::response('ok', 200)]);

        $this->runJob($this->job());

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request): bool {
            $timestamp = $request->header('X-Byomailer-Timestamp')[0];
            $expected = WebhookSignature::sign($timestamp, $request->body(), VisualAutomationWebhookSecret::for(42));

            return $request->url() === 'https://hooks.example.com/in'
                && $request->method() === 'POST'
                && $request->data() === ['event' => SendVisualAutomationWebhookJob::EVENT, 'contact' => ['id' => 1]]
                && $request->hasHeader(WebhookSignature::HEADER, $expected)
                && $request->hasHeader('X-Byomailer-Event', SendVisualAutomationWebhookJob::EVENT)
                && $request->hasHeader('X-Byomailer-Delivery', 'delivery-uuid')
                && $request->hasHeader('User-Agent', 'BYOMailer-Webhook/1.0');
        });
    }

    public function test_the_signing_secret_is_different_for_each_automation(): void
    {
        $this->assertNotSame(VisualAutomationWebhookSecret::for(1), VisualAutomationWebhookSecret::for(2));
        $this->assertSame(64, strlen(VisualAutomationWebhookSecret::for(1)));
    }

    public function test_it_refuses_an_address_that_resolves_to_a_private_ip_at_send_time(): void
    {
        Http::fake();
        Log::spy();
        $this->resolvedIp = '169.254.169.254';

        $this->runJob($this->job());

        Http::assertNothingSent();
        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $message, array $context): bool => $context['reason'] === 'blocked_address'
                && $context['visual_automation_id'] === 42
                && ! str_contains((string) json_encode($context), '169.254'),
        );
    }

    public function test_a_non_success_status_throws_so_that_the_queue_retries(): void
    {
        Http::fake(['*' => Http::response('nope', 503)]);

        $this->expectException(RequestException::class);

        $this->runJob($this->job());
    }

    public function test_it_does_not_follow_a_redirect(): void
    {
        Http::fake(['*' => Http::response('', 302, ['Location' => 'https://169.254.169.254/'])]);

        try {
            $this->runJob($this->job());
            $this->fail('A redirect must count as a failure.');
        } catch (RequestException) {
            Http::assertSentCount(1);
        }
    }

    /**
     * @return array<string, array{0: Throwable, 1: string}>
     */
    public static function failures(): array
    {
        return [
            'timeout' => [new ConnectionException('cURL error 28: Operation timed out after 10001 milliseconds'), 'timeout'],
            'connection' => [new ConnectionException('cURL error 7: Failed to connect to 93.184.216.34'), 'connection_failed'],
            'other' => [new RuntimeException('secret detail of the contact'), 'unexpected_error'],
        ];
    }

    #[DataProvider('failures')]
    public function test_the_final_failure_logs_a_classified_reason(Throwable $exception, string $reason): void
    {
        Log::spy();

        $this->job()->failed($exception);

        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $message, array $context): bool => $context['reason'] === $reason
                && $context['node_id'] === 'action-1'
                && ! str_contains((string) json_encode($context), 'secret detail'),
        );
    }

    public function test_the_final_failure_logs_the_http_status(): void
    {
        Http::fake(['*' => Http::response('body with detail', 500)]);
        Log::spy();

        try {
            $this->runJob($this->job());
        } catch (RequestException $exception) {
            $this->job()->failed($exception);
        }

        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $message, array $context): bool => $context['reason'] === 'http_status'
                && $context['status'] === 500
                && ! str_contains((string) json_encode($context), 'body with detail'),
        );
    }

    public function test_a_failed_webhook_does_not_stop_the_flow(): void
    {
        Http::fake(['*' => Http::response('down', 500)]);
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $contact = Contact::factory()->for($user)->create();
        $tag = Tag::factory()->for($user)->create();
        $automation = VisualAutomation::factory()->for($user)->live()->create(['workflow' => [
            'nodes' => [
                ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => ['trigger_type' => 'tag_added']],
                ['id' => 'action-1', 'type' => 'action', 'position' => ['x' => 0, 'y' => 200], 'data' => ['action_type' => 'webhook', 'url' => 'https://hooks.example.com/in']],
                ['id' => 'action-2', 'type' => 'action', 'position' => ['x' => 0, 'y' => 400], 'data' => ['action_type' => 'add_tag', 'value' => $tag->id]],
            ],
            'edges' => [
                ['id' => 'edge-1', 'source' => 'trigger-1', 'target' => 'action-1'],
                ['id' => 'edge-2', 'source' => 'action-1', 'target' => 'action-2'],
            ],
        ]]);
        $engine = app(VisualAutomationEngine::class);

        $enrollment = $engine->enroll($automation, $contact);
        $engine->processAllPending();

        Http::assertSentCount(1);
        $this->assertSame('completed', $enrollment->steps()->where('node_id', 'action-1')->value('status'));
        $this->assertTrue($contact->tags()->whereKey($tag->id)->exists());
        $this->assertSame('completed', $enrollment->refresh()->status);
    }
}

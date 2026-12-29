<?php

namespace Tests\Unit\Config;

use App\Listeners\WebhookEventListener;
use Illuminate\Contracts\Queue\ShouldQueue;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Each supervisor is one more PHP process, so several queues share one
 * supervisor. These tests make sure that each queue has workers, and that a
 * job keeps the limits of its queue in a shared supervisor.
 */
class HorizonSupervisorsTest extends TestCase
{
    /**
     * The longest time in seconds that a job of each queue can run. The
     * timeout of a shared supervisor is the longest one of its queues, so a
     * job of a faster queue sets its own `$timeout`.
     */
    private const QUEUE_TIMEOUTS = [
        'default' => 120,
        'automations' => 60,
        'tracking-domains' => 90,
        'ses-events' => 60,
        'webhooks' => 30,
        'sequences' => 120,
        'newsletter' => 300,
    ];

    public function test_each_queue_of_the_code_is_in_exactly_one_supervisor(): void
    {
        $supervised = collect(config('horizon.defaults'))->pluck('queue')->flatten();

        $this->assertSame(
            $supervised->unique()->sort()->values()->all(),
            $supervised->sort()->values()->all(),
            'A queue is in more than one supervisor.',
        );
        $this->assertSame(
            $this->queuesOfTheCode(),
            $supervised->sort()->values()->all(),
            'A queue of the code has no supervisor in config/horizon.php, or a supervisor has a queue that the code does not use.',
        );
    }

    /**
     * The scan of the code finds a queue name only when it is a literal.
     */
    public function test_each_queue_name_in_the_code_is_a_literal(): void
    {
        foreach ($this->appFiles() as $path => $source) {
            $this->assertDoesNotMatchRegularExpression(
                '/\b(?:onQueue|allOnQueue)\(\s*[^\'\s)]/',
                $source,
                "{$path} sets a queue with an expression, so the test of the supervisors cannot see the queue.",
            );
        }
    }

    public function test_each_environment_runs_all_the_supervisors(): void
    {
        $supervisors = array_keys(config('horizon.defaults'));

        $this->assertSame(['production', 'local'], array_keys(config('horizon.environments')));

        foreach (config('horizon.environments') as $environment => $plan) {
            $this->assertSame($supervisors, array_keys($plan), "The environment {$environment} does not run all the supervisors.");
        }
    }

    /**
     * With `balance` => false, one group of workers reads all the queues of
     * the supervisor, and an idle queue has no worker of its own.
     */
    public function test_the_queues_of_a_supervisor_share_their_workers(): void
    {
        $this->assertSame(['sending', 'background'], array_keys(config('horizon.defaults')));

        foreach (config('horizon.defaults') as $name => $supervisor) {
            $this->assertFalse($supervisor['balance'], "The supervisor {$name} keeps workers for each queue.");
        }
    }

    /**
     * During a send, chunks that wait for the send limit always stay in
     * `newsletter`. In a shared supervisor, a bulk opt-in in `sequences` stops
     * the send, or the send stops the sequences.
     */
    public function test_the_newsletters_have_their_own_workers(): void
    {
        $this->assertSame(['newsletter'], config('horizon.defaults.sending.queue'));
    }

    /**
     * A worker reads the queues in this order. An import can fill `default` for
     * many minutes, and a slow endpoint can hold a worker for 10 seconds. The
     * queues with short jobs come before them.
     */
    public function test_the_queues_that_can_hold_the_workers_come_last(): void
    {
        $this->assertSame(
            ['ses-events', 'automations', 'sequences', 'tracking-domains', 'default', 'webhooks'],
            config('horizon.defaults.background.queue'),
        );
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: int, 3: int}>
     */
    public static function workerLimits(): array
    {
        return [
            'sending' => ['sending', 'HORIZON_SENDING_MAX_PROCESSES', 2, 1],
            'background' => ['background', 'HORIZON_BACKGROUND_MAX_PROCESSES', 4, 2],
        ];
    }

    #[DataProvider('workerLimits')]
    public function test_the_environment_sets_the_maximum_number_of_workers(string $supervisor, string $variable, int $default, int $minimum): void
    {
        $this->assertSame($default, $this->supervisor($supervisor, $variable, null)['maxProcesses']);
        $this->assertSame($minimum, $this->supervisor($supervisor, $variable, null)['minProcesses']);
        $this->assertSame(8, $this->supervisor($supervisor, $variable, '8')['maxProcesses']);
        $this->assertStringContainsString("# {$variable}={$default}\n", (string) file_get_contents(base_path('.env.example')));
    }

    /**
     * Horizon refuses a minimum below 1. With a maximum below the minimum, the
     * number of workers is not correct.
     */
    #[DataProvider('workerLimits')]
    public function test_a_maximum_of_one_also_limits_the_minimum(string $supervisor, string $variable, int $default, int $minimum): void
    {
        $config = $this->supervisor($supervisor, $variable, '1');

        $this->assertSame(1, $config['maxProcesses']);
        $this->assertSame(1, $config['minProcesses']);

        foreach (['', '0'] as $value) {
            $config = $this->supervisor($supervisor, $variable, $value);

            $this->assertSame($default, $config['maxProcesses'], "The value '{$value}' must give the default.");
            $this->assertSame($minimum, $config['minProcesses'], "The value '{$value}' must give the default.");
        }
    }

    public function test_no_queued_class_runs_longer_than_the_limit_of_its_queue(): void
    {
        $supervisors = $this->supervisorsByQueue();

        foreach ($this->queuedClasses() as $class => $queue) {
            $timeout = (new ReflectionClass($class))->getDefaultProperties()['timeout'] ?? $supervisors[$queue]['timeout'];

            $this->assertLessThanOrEqual(
                self::QUEUE_TIMEOUTS[$queue],
                $timeout,
                "{$class} can hold a worker for {$timeout} seconds. Set a \$timeout for the queue {$queue}.",
            );
        }
    }

    /**
     * The supervisor gives 3 attempts to a job with no `$tries`.
     */
    public function test_the_webhook_listener_keeps_five_attempts(): void
    {
        $this->assertSame(5, (new ReflectionClass(WebhookEventListener::class))->getDefaultProperties()['tries'] ?? null);

        foreach (config('horizon.defaults') as $supervisor) {
            $this->assertSame(3, $supervisor['tries']);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function supervisor(string $name, string $variable, ?string $value): array
    {
        $saved = [$_ENV[$variable] ?? null, $_SERVER[$variable] ?? null, getenv($variable)];
        $this->setEnv($variable, $value);

        try {
            return (require base_path('config/horizon.php'))['defaults'][$name];
        } finally {
            $this->setEnv($variable, $saved[0] ?? $saved[1] ?? ($saved[2] === false ? null : $saved[2]));
        }
    }

    private function setEnv(string $key, ?string $value): void
    {
        if ($value === null) {
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);

            return;
        }

        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
        putenv("{$key}={$value}");
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function supervisorsByQueue(): array
    {
        return collect(config('horizon.defaults'))
            ->flatMap(fn (array $supervisor): array => array_fill_keys($supervisor['queue'], $supervisor))
            ->all();
    }

    /**
     * Laravel uses `default` when a job sets no queue.
     *
     * @return array<int, string>
     */
    private function queuesOfTheCode(): array
    {
        return collect($this->appFiles())
            ->flatMap(fn (string $source): array => $this->queuesOf($source))
            ->push('default')
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * @return array<class-string, string>
     */
    private function queuedClasses(): array
    {
        $classes = [];

        foreach ($this->appFiles() as $path => $source) {
            $class = 'App\\'.str_replace(['/', '.php'], ['\\', ''], $path);

            if (! str_contains($source, 'ShouldQueue') || ! is_subclass_of($class, ShouldQueue::class)) {
                continue;
            }

            $reflection = new ReflectionClass($class);

            $classes[$class] = $reflection->hasMethod('viaQueue')
                ? $reflection->newInstanceWithoutConstructor()->viaQueue()
                : $this->queuesOf($source)[0] ?? 'default';
        }

        return $classes;
    }

    /**
     * The queue names in `onQueue('x')`, `$queue = 'x'` and `viaQueue()`.
     *
     * @return array<int, string>
     */
    private function queuesOf(string $source): array
    {
        preg_match_all(
            '/(?:onQueue\(|allOnQueue\(|string \$queue = |function viaQueue\(\): string\s*\{\s*return )\'([^\']+)\'/',
            $source,
            $matches,
        );

        return $matches[1];
    }

    /**
     * @return array<string, string>
     */
    private function appFiles(): array
    {
        return collect(Finder::create()->files()->in(app_path())->name('*.php')->sortByName())
            ->mapWithKeys(fn ($file): array => [$file->getRelativePathname() => $file->getContents()])
            ->all();
    }
}

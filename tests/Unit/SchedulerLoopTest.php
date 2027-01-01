<?php

namespace Tests\Unit;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The Docker image and Supervisor run deploy/scheduler.sh. These tests replace
 * `date`, `sleep` and `php` with small scripts, so a minute takes no time.
 */
class SchedulerLoopTest extends TestCase
{
    private const MINUTE = 60;

    /** 30 seconds after the start of a minute. */
    private const START = 1500 * self::MINUTE + 30;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/scheduler-loop-'.bin2hex(random_bytes(6));
        mkdir($this->directory.'/bin', 0755, true);
        file_put_contents($this->directory.'/clock', (string) self::START);

        $this->command('date', 'cat "$TEST_DIR/clock"');
        $this->command('php', 'echo "$*" >> "$TEST_DIR/runs"');
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->directory);

        parent::tearDown();
    }

    public function test_it_starts_the_schedule_at_the_start_of_each_minute(): void
    {
        $this->wakeAt(1501 * self::MINUTE, 1502 * self::MINUTE, 1503 * self::MINUTE + 1);

        $this->runLoop();

        $this->assertSame(['30', '60', '60', '59'], $this->lines('sleeps'));
        $this->assertRuns(3);
        $this->assertSame(['artisan schedule:run'], array_values(array_unique($this->lines('runs'))));
    }

    public function test_a_slow_run_does_not_delay_the_next_minute(): void
    {
        $this->command('php', 'echo start >> "$TEST_DIR/runs"; '.$this->realSleep().' 5; echo end >> "$TEST_DIR/ends"');
        $this->wakeAt(1501 * self::MINUTE, 1502 * self::MINUTE);

        $this->runLoop();

        $this->assertSame([], $this->lines('ends'));
        $this->assertRuns(2);
    }

    public function test_a_failed_run_does_not_stop_the_loop(): void
    {
        $this->command('php', 'echo failed >> "$TEST_DIR/runs"; exit 255');
        $this->wakeAt(1501 * self::MINUTE, 1502 * self::MINUTE, 1503 * self::MINUTE);

        $this->runLoop();

        $this->assertRuns(3);
    }

    public function test_a_clock_that_moves_back_does_not_start_two_runs_in_one_minute(): void
    {
        $this->wakeAt(1501 * self::MINUTE, 1501 * self::MINUTE + 59, 1502 * self::MINUTE);

        $this->runLoop();

        $this->assertSame(['30', '60', '1', '60'], $this->lines('sleeps'));
        $this->assertRuns(2);
    }

    public function test_it_uses_the_php_command_of_the_argument(): void
    {
        $this->command('php8.4', 'echo "8.4 $*" >> "$TEST_DIR/runs"');
        $this->wakeAt(1501 * self::MINUTE);

        $this->runLoop($this->directory.'/bin/php8.4');

        $this->assertRuns(1);
        $this->assertSame(['8.4 artisan schedule:run'], $this->lines('runs'));
    }

    public function test_it_stops_at_once_on_sigterm(): void
    {
        $this->command('sleep', 'echo "$1" >> "$TEST_DIR/sleeps"; exec '.$this->realSleep().' 20');

        $loop = $this->loop();
        $loop->start();
        $this->waitForLines('sleeps', 1);

        $stoppedAt = microtime(true);
        $loop->signal(SIGTERM);
        $loop->wait();

        $this->assertLessThan(5, microtime(true) - $stoppedAt);
        $this->assertSame(SIGTERM, $loop->getTermSignal());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function filesThatRunTheLoop(): array
    {
        return [
            'the image' => ['deploy/docker/s6-rc.d/byomailer-scheduler/run'],
            'Supervisor' => ['deploy/supervisor/byomailer.conf'],
        ];
    }

    #[DataProvider('filesThatRunTheLoop')]
    public function test_the_service_runs_the_loop(string $file): void
    {
        $contents = $this->projectFile($file);

        $this->assertStringContainsString('deploy/scheduler.sh', $contents);
        $this->assertDoesNotMatchRegularExpression('/artisan schedule:work/', $contents);
    }

    /**
     * systemd does not start a service that still runs. Thus the service must
     * start the run and return, or a slow run makes the timer skip a minute.
     */
    public function test_the_systemd_timer_starts_a_separate_run_each_minute(): void
    {
        $timer = $this->projectFile('deploy/systemd/byomailer-scheduler.timer');
        $service = $this->projectFile('deploy/systemd/byomailer-scheduler.service');

        $this->assertMatchesRegularExpression('/^OnCalendar=\*:\*:00$/m', $timer);
        $this->assertMatchesRegularExpression('/^AccuracySec=1s$/m', $timer);
        $this->assertMatchesRegularExpression('/^WantedBy=timers\.target$/m', $timer);
        $this->assertMatchesRegularExpression('/^Type=oneshot$/m', $service);
        $this->assertMatchesRegularExpression('/^ExecStart=\/usr\/bin\/systemd-run .*--uid=www-data/m', $service);
        $this->assertStringContainsString('/usr/bin/php artisan schedule:run', $service);
        $this->assertStringNotContainsString('[Install]', $service);
    }

    /**
     * The base image sets SIGQUIT, and the s6 process 1 ignores it. The loop and
     * the other services then run until Docker kills the container.
     */
    public function test_the_image_stops_with_a_signal_that_s6_obeys(): void
    {
        $this->assertMatchesRegularExpression('/^STOPSIGNAL SIGTERM$/m', $this->projectFile('Dockerfile'));
    }

    private function projectFile(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2).'/'.$path);
    }

    private function command(string $name, string $script): void
    {
        file_put_contents($this->directory.'/bin/'.$name, "#!/bin/sh\n{$script}\n");
        chmod($this->directory.'/bin/'.$name, 0755);
    }

    private function realSleep(): string
    {
        return is_executable('/usr/bin/sleep') ? '/usr/bin/sleep' : '/bin/sleep';
    }

    /**
     * Each `sleep` sets the clock to the next time. When no time is left, it
     * stops the loop.
     */
    private function wakeAt(int ...$times): void
    {
        file_put_contents($this->directory.'/times', implode("\n", $times)."\n");

        $this->command('sleep', <<<'SH'
            echo "$1" >> "$TEST_DIR/sleeps"
            next="$(sed -n "$(wc -l < "$TEST_DIR/sleeps")p" "$TEST_DIR/times")"
            if [ -z "$next" ]; then kill "$PPID"; exit; fi
            echo "$next" > "$TEST_DIR/clock"
            SH);
    }

    private function loop(string ...$arguments): Process
    {
        $process = new Process(
            ['sh', dirname(__DIR__, 2).'/deploy/scheduler.sh', ...$arguments],
            env: ['PATH' => $this->directory.'/bin:'.getenv('PATH'), 'TEST_DIR' => $this->directory],
            timeout: 30,
        );

        return $process->disableOutput();
    }

    /**
     * Run the loop until the `sleep` script stops it. `Process::run()` throws an
     * exception when a signal ends the process, so this method polls.
     */
    private function runLoop(string ...$arguments): void
    {
        $loop = $this->loop(...$arguments);
        $loop->start();

        while ($loop->isRunning()) {
            $loop->checkTimeout();
            usleep(20_000);
        }
    }

    /**
     * @return list<string>
     */
    private function lines(string $file): array
    {
        $path = $this->directory.'/'.$file;

        return is_file($path) ? (array) file($path, FILE_IGNORE_NEW_LINES) : [];
    }

    /** The runs start in the background, so the last one can write late. */
    private function assertRuns(int $count): void
    {
        $this->waitForLines('runs', $count);
        $this->assertCount($count, $this->lines('runs'));
    }

    private function waitForLines(string $file, int $count): void
    {
        $limit = microtime(true) + 10;

        while (count($this->lines($file)) < $count && microtime(true) < $limit) {
            usleep(20_000);
        }
    }
}

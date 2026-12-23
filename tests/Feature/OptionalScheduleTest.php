<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

class OptionalScheduleTest extends TestCase
{
    private function geoIpEvent(): Event
    {
        return $this->scheduledEvent('geoip:download');
    }

    private function scheduledEvent(string $command): Event
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn (Event $event): bool => str_contains((string) $event->command, $command));

        $this->assertNotNull($event);

        return $event;
    }

    public function test_the_geoip_download_does_not_run_without_a_license_key(): void
    {
        config(['services.maxmind.license_key' => null]);

        $this->assertFalse($this->geoIpEvent()->filtersPass($this->app));
    }

    public function test_the_geoip_download_runs_with_a_license_key(): void
    {
        config(['services.maxmind.license_key' => 'license-key']);

        $this->assertTrue($this->geoIpEvent()->filtersPass($this->app));
    }

    public function test_the_failed_job_prune_runs_daily_and_keeps_30_days(): void
    {
        $event = $this->scheduledEvent('queue:prune-failed');

        $this->assertStringEndsWith('queue:prune-failed --hours=720', $event->command);
        $this->assertSame('0 5 * * *', $event->expression);
        $this->assertTrue($event->filtersPass($this->app));
    }

    public function test_the_failed_job_prune_does_not_run_with_a_driver_that_cannot_prune(): void
    {
        foreach ([null, 'null', 'dynamodb'] as $driver) {
            config(['queue.failed.driver' => $driver]);

            $this->assertFalse($this->scheduledEvent('queue:prune-failed')->filtersPass($this->app));
        }
    }
}

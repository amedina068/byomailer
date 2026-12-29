<?php

namespace Tests\Feature;

use App\Models\EmailLog;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmailLogRetentionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->startOfSecond());
    }

    public function test_the_prune_deletes_only_the_logs_older_than_90_days_for_each_client(): void
    {
        $oldOfFirstClient = $this->logFrom(91);
        $oldOfSecondClient = $this->logFrom(200);
        $onTheLimit = $this->logFrom(90);
        $recent = $this->logFrom(1);

        $this->prune();

        $this->assertNotSame($oldOfFirstClient->client_id, $oldOfSecondClient->client_id);
        $this->assertModelMissing($oldOfFirstClient);
        $this->assertModelMissing($oldOfSecondClient);
        $this->assertModelExists($onTheLimit);
        $this->assertModelExists($recent);
    }

    public function test_the_prune_deletes_all_the_logs_when_all_are_old(): void
    {
        $this->logFrom(91);
        $this->logFrom(120);

        $this->prune();

        $this->assertSame(0, EmailLog::withoutGlobalScopes()->count());
    }

    public function test_the_prune_never_deletes_a_recent_log_with_a_low_id(): void
    {
        $recent = $this->logFrom(1);
        $this->logFrom(120);

        $this->prune();

        $this->assertModelExists($recent);
    }

    public function test_the_retention_time_comes_from_the_config(): void
    {
        config(['email-logs.retention_days' => 30]);
        $old = $this->logFrom(31);
        $recent = $this->logFrom(29);

        $this->prune();

        $this->assertModelMissing($old);
        $this->assertModelExists($recent);
    }

    public function test_zero_days_keeps_all_the_logs(): void
    {
        config(['email-logs.retention_days' => 0]);
        $old = $this->logFrom(2000);

        $this->prune();

        $this->assertModelExists($old);
    }

    public function test_the_prune_of_the_logs_is_in_the_schedule(): void
    {
        $commands = collect(app(Schedule::class)->events())->map(fn ($event): string => (string) $event->command);

        $this->assertTrue($commands->contains(
            fn (string $command): bool => str_contains($command, 'model:prune') && str_contains($command, 'EmailLog'),
        ));
    }

    private function logFrom(int $daysAgo): EmailLog
    {
        return EmailLog::factory()->create(['logged_at' => now()->subDays($daysAgo)]);
    }

    private function prune(): void
    {
        $this->artisan('model:prune', ['--model' => [EmailLog::class]])->assertSuccessful();
    }
}

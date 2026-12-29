<?php

namespace Tests\Feature;

use App\Events\ContactClickedLink;
use App\Events\ContactSequenceFinished;
use App\Jobs\ProcessSesEventJob;
use App\Jobs\SendSequenceContactMailJob;
use App\Models\Automation;
use App\Models\Contact;
use App\Models\ContactMail;
use App\Models\EmailCredential;
use App\Models\EmailLog;
use App\Models\Newsletter;
use App\Models\Sequence;
use App\Models\SequenceStep;
use App\Models\Tag;
use App\Models\User;
use App\Services\GeoIpService;
use App\Services\SequenceStepScheduler;
use App\Support\Tenant;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsSesNotifications;
use Tests\TestCase;

/**
 * SQLite has no deadlocks, so these tests throw the MySQL error themselves.
 * They prove what a retry writes. They do not prove the lock order.
 */
class ContactDeadlockRetryTest extends TestCase
{
    use BuildsSesNotifications;
    use RefreshDatabase;

    private int $deadlocks = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-01-15 10:00:00'));

        // Laravel runs only the outer transaction again. Close the transaction
        // of the test, so that the code under test opens the outer one. The
        // next test then migrates the database again.
        DB::rollBack();
        $transactions = new DatabaseTransactionsManager;
        $this->app->instance('db.transactions', $transactions);
        DB::connection()->setTransactionManager($transactions);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function clickStatements(): array
    {
        return [
            'the click row' => ['insert into "contact_mail_clicks"'],
            'the engagement of the contact' => ['update "contacts" set "last_engaged_at"'],
            'the mail' => ['update "contact_mails"'],
            'the email log' => ['update "email_logs"'],
        ];
    }

    #[DataProvider('clickStatements')]
    public function test_a_click_is_stored_one_time_after_a_deadlock(string $statement): void
    {
        $mail = $this->newsletterMail();
        $this->liveLinkAutomation($this->contactOf($mail));
        $linkEvents = $this->countEvents(ContactClickedLink::class);
        $this->deadlockOn($statement);

        ProcessSesEventJob::dispatchSync($this->sesNotification([$this->event($mail, 'Click', [
            'link' => 'https://example.com/pricing',
            'linkTags' => ['bm_link' => ['pricing']],
        ])]));

        $this->assertSame(1, $this->deadlocks);
        $this->assertDatabaseCount('contact_mail_clicks', 1);
        $this->assertSame(1, $linkEvents->count);
        $this->assertSame('opened', $mail->refresh()->status);
        $this->assertEquals(now(), $mail->clicked_at);
        $this->assertEquals(now(), $this->contactOf($mail)->last_engaged_at);
        $this->assertSame('opened', $this->emailLogFor($mail)->status);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function openStatements(): array
    {
        return [
            'the location of the contact' => ['update "contacts" set "timezone"'],
            'the mail' => ['update "contact_mails"'],
        ];
    }

    #[DataProvider('openStatements')]
    public function test_an_open_keeps_its_location_after_a_deadlock(string $statement): void
    {
        $this->mock(GeoIpService::class)
            ->shouldReceive('lookup')
            ->andReturn(['timezone' => 'Europe/London', 'country' => 'GB', 'city' => 'London']);
        $mail = $this->newsletterMail();
        $this->deadlockOn($statement);

        ProcessSesEventJob::dispatchSync($this->sesNotification([$this->event($mail, 'Open', [
            'ipAddress' => '203.0.113.50',
            'userAgent' => 'TestAgent/1.0',
        ])]));

        $mail->refresh();
        $this->assertSame(1, $this->deadlocks);
        $this->assertSame('opened', $mail->status);
        $this->assertSame('203.0.113.50', $mail->open_ip_address);
        $this->assertSame('GB', $mail->open_country);
        $this->assertSame('Europe/London', $this->contactOf($mail)->timezone);
        $this->assertSame('GB', $this->contactOf($mail)->country);
    }

    public function test_a_soft_bounce_counts_one_time_after_a_deadlock(): void
    {
        $mail = $this->newsletterMail();
        $this->deadlockOn('update "email_logs"');

        ProcessSesEventJob::dispatchSync($this->sesNotification([$this->event($mail, 'Bounce', ['bounceType' => 'Transient'])]));

        $this->assertSame(1, $this->deadlocks);
        $this->assertSame(1, $this->contactOf($mail)->soft_bounce_count);
        $this->assertSame('bounced', $mail->refresh()->status);
    }

    public function test_a_hard_bounce_suppresses_the_contact_after_a_deadlock(): void
    {
        $mail = $this->newsletterMail();
        $this->deadlockOn('update "contact_mails"');

        ProcessSesEventJob::dispatchSync($this->sesNotification([$this->event($mail, 'Bounce', ['bounceType' => 'Permanent'])]));

        $this->assertSame(1, $this->deadlocks);
        $this->assertEquals(now(), $this->contactOf($mail)->unsubscribed_at);
        $this->assertDatabaseCount('blacklisted_emails', 1);
        $this->assertSame('bounced', $mail->refresh()->status);
    }

    public function test_a_delivery_schedules_the_next_step_one_time_after_a_deadlock(): void
    {
        [$contact, $sequence, $firstStep, $lastStep] = $this->enrolledContact();
        $mail = $this->mailFor($contact, $firstStep);
        $this->deadlockOn('insert into "contact_mails"');

        ProcessSesEventJob::dispatchSync($this->sesNotification([$this->event($mail, 'Delivery')]));

        $this->assertSame(1, $this->deadlocks);
        $this->assertSame('delivered', $mail->refresh()->status);
        $this->assertSame('pending', $this->mailFor($contact, $lastStep)->status);
    }

    public function test_the_third_deadlock_fails_the_job_and_writes_nothing(): void
    {
        $mail = $this->newsletterMail();
        $this->deadlockOn('update "contact_mails"', times: 3);

        $this->assertThrows(
            fn () => ProcessSesEventJob::dispatchSync($this->sesNotification([$this->event($mail, 'Click', ['link' => 'https://example.com/pricing'])])),
            PDOException::class,
        );

        $this->assertSame(3, $this->deadlocks);
        $this->assertDatabaseCount('contact_mail_clicks', 0);
        $this->assertSame('sent', $mail->refresh()->status);
        $this->assertNull($this->contactOf($mail)->last_engaged_at);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function exitStatements(): array
    {
        return [
            'the pending mails' => ['update "contact_mails"'],
            'the sequence of the contact' => ['update "contact_sequence"'],
        ];
    }

    #[DataProvider('exitStatements')]
    public function test_a_contact_leaves_a_sequence_one_time_after_a_deadlock(string $statement): void
    {
        [$contact, $sequence, $firstStep] = $this->enrolledContact();
        $finishedEvents = $this->countEvents(ContactSequenceFinished::class);
        $this->deadlockOn($statement);

        Tenant::run($contact->client_id, fn () => app(SequenceStepScheduler::class)->exitSequence($contact, $sequence));

        $this->assertSame(1, $this->deadlocks);
        $this->assertSame(1, $finishedEvents->count);
        $this->assertSame('skipped', $this->mailFor($contact, $firstStep)->status);
        $this->assertDatabaseHas('contact_sequence', ['contact_id' => $contact->id, 'completed_at' => now()]);
    }

    /**
     * A deadlock must not mark the mail `failed`, because the contact then
     * gets no more emails of the sequence.
     */
    public function test_a_skipped_step_moves_the_contact_on_after_a_deadlock(): void
    {
        $this->withoutSesSendingLimit();

        [$contact, $sequence, $firstStep, $lastStep] = $this->enrolledContact();
        $tag = Tag::factory()->for($contact->user)->create();
        $firstStep->update(['filters' => [['connector' => 'and', 'category' => 'tags', 'mode' => 'any', 'values' => [$tag->name]]]]);
        $claimToken = now();
        $mail = $this->mailFor($contact, $firstStep);
        $mail->forceFill(['reserved_at' => $claimToken])->save();
        $this->deadlockOn('insert into "contact_mails"');

        $this->app->call([new SendSequenceContactMailJob($contact->user, [$mail->id], $claimToken), 'handle']);

        $this->assertSame(1, $this->deadlocks);
        $this->assertSame('skipped', $mail->refresh()->status);
        $this->assertNull($mail->reserved_at);
        $this->assertSame('pending', $this->mailFor($contact, $lastStep)->status);
    }

    /**
     * Throw the error of a MySQL deadlock before the first statements that
     * start with this SQL. MySQL quotes the names with backticks, and SQLite
     * with double quotes.
     */
    private function deadlockOn(string $statement, int $times = 1): void
    {
        DB::connection()->beforeExecuting(function (string $query) use ($statement, $times): void {
            if ($this->deadlocks < $times && Str::startsWith(str_replace('`', '"', $query), $statement)) {
                $this->deadlocks++;

                throw new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
            }
        });
    }

    /**
     * @param  class-string  $event
     * @return object{count: int}
     */
    private function countEvents(string $event): object
    {
        $counter = (object) ['count' => 0];
        Event::listen($event, function () use ($counter): void {
            $counter->count++;
        });

        return $counter;
    }

    private function newsletterMail(): ContactMail
    {
        $contact = Contact::factory()->for(User::factory())->create(['timezone' => null, 'country' => null]);
        $newsletter = Newsletter::factory()->create(['user_id' => $contact->user_id, 'client_id' => $contact->client_id]);
        $mail = ContactMail::factory()->for($contact)->for($newsletter, 'mailable')->create([
            'status' => 'sent',
            'delivered_at' => null,
            'opened_at' => null,
            'clicked_at' => null,
        ]);
        EmailLog::factory()->create([
            'client_id' => $contact->client_id,
            'message_id' => 'message-'.$mail->id,
            'status' => 'sent',
        ]);

        return $mail;
    }

    private function contactOf(ContactMail $mail): Contact
    {
        return Contact::withoutGlobalScopes()->findOrFail($mail->contact_id);
    }

    private function emailLogFor(ContactMail $mail): EmailLog
    {
        return EmailLog::withoutGlobalScopes()->where('message_id', 'message-'.$mail->id)->firstOrFail();
    }

    private function liveLinkAutomation(Contact $contact): void
    {
        Automation::factory()->for($contact->user)->create([
            'type' => 'simple',
            'is_live' => true,
            'condition' => ['type' => 'link_clicked', 'value' => 'pricing'],
            'actions' => [['type' => 'add_tag', 'value' => Tag::factory()->for($contact->user)->create()->id]],
        ]);
    }

    /**
     * @return array{Contact, Sequence, SequenceStep, SequenceStep}
     */
    private function enrolledContact(): array
    {
        $user = User::factory()->create();
        EmailCredential::factory()->for($user)->create();
        $sequence = Sequence::factory()->for($user)->create(['status' => 'live']);
        [$firstStep, $lastStep] = array_map(fn (int $days): SequenceStep => SequenceStep::factory()->for($sequence)->create([
            'delay_days' => $days,
            'delay_type' => 'days',
            'status' => 'live',
        ]), [0, 2]);
        $contact = Contact::factory()->for($user)->create();
        Tenant::run($user->client_id, fn () => $contact->syncSequences([$sequence->id], true));

        return [$contact, $sequence, $firstStep, $lastStep];
    }

    private function mailFor(Contact $contact, SequenceStep $step): ContactMail
    {
        return ContactMail::withoutGlobalScopes()
            ->where('contact_id', $contact->id)
            ->where('mailable_type', SequenceStep::class)
            ->where('mailable_id', $step->id)
            ->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function event(ContactMail $mail, string $type, array $data = []): array
    {
        return [
            'eventType' => $type,
            'mail' => [
                'messageId' => 'message-'.$mail->id,
                'tags' => ['contact_mail_id' => [(string) $mail->id]],
            ],
            Str::lower($type) => ['timestamp' => now()->toISOString(), ...$data],
        ];
    }
}

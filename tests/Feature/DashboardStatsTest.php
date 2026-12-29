<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\ContactMail;
use App\Models\ContactMailClick;
use App\Models\Newsletter;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DashboardStatsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // On day 15, the month starts before the 7-day window and its margin.
        Carbon::setTestNow('2026-03-15 12:00:00');
    }

    public function test_the_first_response_does_not_read_the_mails(): void
    {
        $user = User::factory()->create();
        ContactMail::factory()->for(Contact::factory()->for($user))->sent()->create();

        $queries = $this->mailQueriesDuring(fn () => $this->visit($user)
            ->assertInertia(fn (Assert $page) => $page->missing('stats')));

        $this->assertSame([], $queries);
    }

    public function test_the_mail_query_uses_the_index_on_the_send_date(): void
    {
        $user = User::factory()->create();

        $queries = $this->mailQueriesDuring(fn () => $this->assertStats($user, ['weeklyStats.sent' => 0]));

        $this->assertMatchesRegularExpression(
            '/from [`"]contact_mails[`"] .*contact_mails_client_sent_at_index.* where .*[`"]sent_at[`"] >= \?/i',
            $queries[0],
        );
    }

    public function test_an_event_that_comes_days_after_the_send_counts(): void
    {
        // On day 2, the month starts after the 7-day window, so only the margin includes the old mails.
        Carbon::setTestNow('2026-03-02 12:00:00');
        $user = User::factory()->create();
        $contact = Contact::factory()->for($user)->create();
        $sentBeforeTheWindow = ['sent_at' => now()->subDays(10)];

        ContactMail::factory()->for($contact)->bounced()->create($sentBeforeTheWindow);
        ContactMail::factory()->for($contact)->delivered()->create($sentBeforeTheWindow);

        $this->assertStats($user, [
            'weeklyStats.sent' => 0,
            'weeklyStats.bounced' => 1,
            'weeklyStats.delivered' => 1,
            'monthlySesCost.emails_sent' => 0,
        ]);
    }

    public function test_the_mail_query_does_not_read_mails_from_before_the_margin(): void
    {
        Carbon::setTestNow('2026-03-02 12:00:00');
        $user = User::factory()->create();
        $contact = Contact::factory()->for($user)->create();

        ContactMail::factory()->for($contact)->bounced()->create(['sent_at' => now()->subDays(20)]);

        $this->assertStats($user, ['weeklyStats.bounced' => 0]);
    }

    public function test_the_month_counts_from_its_first_day(): void
    {
        Carbon::setTestNow('2026-03-31 12:00:00');
        $user = User::factory()->create();
        $contact = Contact::factory()->for($user)->create();

        ContactMail::factory()->for($contact)->sent(Carbon::parse('2026-03-01 00:00:00'))->create();
        ContactMail::factory()->for($contact)->sent(Carbon::parse('2026-02-28 23:59:59'))->create();

        $this->assertStats($user, [
            'monthlySesCost.emails_sent' => 1,
            'weeklyStats.sent' => 0,
        ]);
    }

    public function test_unsubscribes_count_contacts_and_do_not_depend_on_the_send_date(): void
    {
        $user = User::factory()->create();
        $contact = Contact::factory()->for($user)->create(['unsubscribed_at' => now()->subDay(), 'unsubscribed_by_contact' => true]);
        Contact::factory()->for($user)->create(['unsubscribed_at' => now()->subDays(8), 'unsubscribed_by_contact' => true]);
        // The app unsubscribed this contact after a hard bounce.
        Contact::factory()->for($user)->create(['unsubscribed_at' => now()->subDay(), 'unsubscribed_by_contact' => false]);

        ContactMail::factory()->count(2)->for($contact)->unsubscribed()->create(['sent_at' => now()->subMonths(4)]);

        $this->assertStats($user, ['weeklyStats.unsubscribed' => 1]);
    }

    public function test_the_stats_do_not_include_another_client(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $otherContact = Contact::factory()->for($other)->create(['unsubscribed_at' => now(), 'unsubscribed_by_contact' => true]);
        $otherMail = ContactMail::factory()->for($otherContact)->bounced()->create();
        ContactMailClick::factory()->create([
            'contact_mail_id' => $otherMail->id,
            'contact_id' => $otherContact->id,
            'clicked_at' => now(),
        ]);

        // The other client opens the dashboard first, so its numbers are in the cache.
        $this->assertStats($other, [
            'weeklyStats.sent' => 1,
            'weeklyStats.bounced' => 1,
            'weeklyStats.unsubscribed' => 1,
            'weeklyStats.clicked' => 1,
        ]);
        $this->assertStats($user, [
            'monthlySesCost.emails_sent' => 0,
            'weeklyStats.sent' => 0,
            'weeklyStats.bounced' => 0,
            'weeklyStats.unsubscribed' => 0,
            'weeklyStats.clicked' => 0,
        ]);
    }

    public function test_the_stats_stay_in_the_cache_for_sixty_seconds(): void
    {
        $user = User::factory()->create();
        $contact = Contact::factory()->for($user)->create();
        ContactMail::factory()->for($contact)->sent()->create();
        $this->assertStats($user, ['weeklyStats.sent' => 1]);

        ContactMail::factory()->for($contact)->sent()->create();
        $this->assertStats($user, ['weeklyStats.sent' => 1]);

        $this->travel(61)->seconds();
        $this->assertStats($user, ['weeklyStats.sent' => 2]);
    }

    public function test_the_latest_newsletters_read_the_mails_with_one_query(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $newsletters = Newsletter::factory()->count(6)->for($user)->create(['status' => 'sent', 'sent_at' => now()]);
        $latest = $newsletters->last();
        $latest->message()->update(['subject' => 'Launch email']);
        $contacts = Contact::factory()->count(7)->for($user)->create();

        foreach (['pending', 'sent', 'opened', 'clicked', 'bounced', 'unsubscribed', 'complained'] as $index => $state) {
            ContactMail::factory()->for($contacts[$index])->for($latest, 'mailable')->{$state}()->create();
        }

        // This row is in the wrong client, so the counts must not include it.
        ContactMail::factory()
            ->for(Contact::factory()->for(User::factory()))
            ->for($latest, 'mailable')
            ->sent()
            ->create();

        $queries = $this->mailQueriesDuring(fn () => $this->visit($user)
            ->assertInertia(fn (Assert $page) => $page->loadDeferredProps('default', fn (Assert $reload) => $reload
                ->has('latestNewsletters', 5)
                ->where('latestNewsletters.0.id', $latest->id)
                ->where('latestNewsletters.0.subject', 'Launch email')
                ->where('latestNewsletters.0.metrics', [
                    'total' => 7,
                    'sent' => 6,
                    'delivered' => 4,
                    'pending' => 1,
                    'opened' => 2,
                    'clicked' => 1,
                    'bounced' => 1,
                    'unsubscribed' => 1,
                    'complained' => 1,
                    'delivery_rate' => 66.7,
                    'open_rate' => 33.3,
                    'click_rate' => 16.7,
                    'unsubscribe_rate' => 16.7,
                ])
                ->where('latestNewsletters.4.metrics.total', 0)
                ->where('latestNewsletters.4.metrics.open_rate', null))));

        $this->assertCount(1, $queries);
        $this->assertSame(1, preg_match_all('/from [`"]contact_mails[`"]/i', $queries[0]));
    }

    private function visit(User $user): TestResponse
    {
        return $this->actingAs($user)->get(route('dashboard'))->assertOk();
    }

    /**
     * @param  array<string, int>  $expected
     */
    private function assertStats(User $user, array $expected): void
    {
        $this->visit($user)->assertInertia(fn (Assert $page) => $page
            ->loadDeferredProps('stats', function (Assert $reload) use ($expected): void {
                foreach ($expected as $path => $value) {
                    $reload->where("stats.{$path}", $value);
                }
            }));
    }

    /**
     * @return list<string> The queries that read `contact_mails`.
     */
    private function mailQueriesDuring(Closure $callback): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $callback();
        DB::disableQueryLog();

        return collect(DB::getQueryLog())
            ->pluck('query')
            ->filter(fn (string $query): bool => preg_match('/(from|join) [`"]contact_mails[`"]/i', $query) === 1)
            ->values()
            ->all();
    }
}

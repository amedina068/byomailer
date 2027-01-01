<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\ContactMail;
use App\Models\Newsletter;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class NewsletterListTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_list_sends_only_the_fields_that_the_page_shows(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $newsletter = Newsletter::factory()->for($user)->create(['title' => 'April', 'ab_test_enabled' => true]);
        $newsletter->message()->update(['subject' => 'Hello', 'html_content' => 'SECRET-BODY', 'text_content' => 'SECRET-BODY']);

        $response = $this->visit($user);

        $response->assertDontSee('SECRET-BODY');
        $response->assertInertia(fn (Assert $page) => $page->has('newsletters.0', fn (Assert $row) => $row
            ->where('id', $newsletter->id)
            ->where('title', 'April')
            ->where('subject', 'Hello')
            ->where('status', 'draft')
            ->where('scheduled_at', $newsletter->scheduled_at?->toJSON())
            ->where('sent_at', null)
            ->where('ab_test_enabled', true)
            ->where('project_ids', [])));
    }

    public function test_the_first_response_reads_no_mails_and_no_bodies(): void
    {
        $user = User::factory()->create();
        $this->newsletterWithMails($user, 2, ['ab_test_enabled' => true]);

        $queries = $this->queriesDuring(fn () => $this->visit($user)
            ->assertInertia(fn (Assert $page) => $page->has('newsletters', 1)->missing('metrics')));

        $this->assertSame([], $this->readsOf('contact_mails', $queries));
        $this->assertCount(1, $this->readsOf('messages', $queries));
        $this->assertDoesNotMatchRegularExpression('/\*|_content/', $this->readsOf('messages', $queries)[0]);
    }

    public function test_the_metrics_arrive_after_the_list(): void
    {
        $user = User::factory()->create();
        $newsletter = $this->newsletterWithMails($user, 1, ['total_contacts_reached' => 10]);
        ContactMail::factory()->for(Contact::factory()->for($user))->forNewsletter($newsletter)->clicked()->create();
        ContactMail::factory()->for(Contact::factory()->for($user))->forNewsletter($newsletter)->unsubscribed()->create();
        $draft = Newsletter::factory()->for($user)->create();

        $this->assertMetrics($user, [
            $newsletter->id => ['total' => 10, 'sent' => 3, 'open_rate' => 33.3, 'click_rate' => 33.3, 'unsubscribe_rate' => 33.3],
            $draft->id => ['total' => 0, 'sent' => 0, 'open_rate' => null, 'click_rate' => null, 'unsubscribe_rate' => null],
        ]);
    }

    public function test_the_metrics_of_an_old_newsletter_stay_in_the_cache_for_one_day(): void
    {
        $user = User::factory()->create();
        $old = $this->newsletterWithMails($user, 1, ['status' => 'sent', 'sent_at' => now()->subDays(8)]);
        $failed = $this->newsletterWithMails($user, 1, ['status' => 'failed', 'sent_at' => null, 'updated_at' => now()->subDays(8)]);
        $this->assertSentCounts($user, [$old->id => 1, $failed->id => 1]);

        $this->addMails($old, 1);
        $this->addMails($failed, 1);
        $queries = $this->queriesDuring(fn () => $this->assertSentCounts($user, [$old->id => 1, $failed->id => 1]));
        $this->assertSame([], $this->readsOf('contact_mails', $queries));

        $this->travel(25)->hours();
        $this->assertSentCounts($user, [$old->id => 2, $failed->id => 2]);
    }

    public function test_the_metrics_of_a_newsletter_that_sends_or_was_sent_in_the_last_days_are_live(): void
    {
        $user = User::factory()->create();
        $newsletters = [
            $this->newsletterWithMails($user, 1, ['status' => 'sent', 'sent_at' => now()->subDays(6)]),
            $this->newsletterWithMails($user, 1, ['status' => 'queued', 'sent_at' => null, 'updated_at' => now()->subDays(30)]),
            $this->newsletterWithMails($user, 1, ['status' => 'ab_testing', 'sent_at' => null, 'updated_at' => now()->subDays(30)]),
        ];
        $ids = array_column($newsletters, 'id');
        $this->assertSentCounts($user, array_fill_keys($ids, 1));

        foreach ($newsletters as $newsletter) {
            $this->addMails($newsletter, 1);
        }

        $this->assertSentCounts($user, array_fill_keys($ids, 2));
    }

    public function test_a_newsletter_that_becomes_old_gets_its_final_live_metrics(): void
    {
        $user = User::factory()->create();
        $old = $this->newsletterWithMails($user, 1, ['status' => 'sent', 'sent_at' => now()->subDays(20)]);
        $recent = $this->newsletterWithMails($user, 1, ['status' => 'sent', 'sent_at' => now()->subDays(7)->addHour()]);
        $this->assertSentCounts($user, [$old->id => 1, $recent->id => 1]);

        $this->addMails($recent, 2);
        $this->travel(2)->hours();

        $this->assertSentCounts($user, [$old->id => 1, $recent->id => 3]);
    }

    public function test_a_client_does_not_get_the_newsletters_or_the_cached_metrics_of_another_client(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $sentLongAgo = ['status' => 'sent', 'sent_at' => now()->subDays(20)];
        $otherNewsletter = $this->newsletterWithMails($other, 3, $sentLongAgo);
        $newsletter = $this->newsletterWithMails($user, 1, $sentLongAgo);

        // The other client opens the page first, so its metrics are in the cache.
        $this->assertSentCounts($other, [$otherNewsletter->id => 3]);
        $this->assertSentCounts($user, [$newsletter->id => 1]);

        $this->visit($user)->assertInertia(fn (Assert $page) => $page
            ->has('newsletters', 1)
            ->where('newsletters.0.id', $newsletter->id));
    }

    public function test_an_account_without_newsletters_gets_empty_metrics(): void
    {
        $this->assertMetrics(User::factory()->create(), []);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function newsletterWithMails(User $user, int $mails, array $attributes = []): Newsletter
    {
        $newsletter = Newsletter::factory()->for($user)->create($attributes);
        $this->addMails($newsletter, $mails);

        return $newsletter;
    }

    private function addMails(Newsletter $newsletter, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            ContactMail::factory()
                ->for(Contact::factory()->state(['user_id' => $newsletter->user_id]))
                ->forNewsletter($newsletter)
                ->sent()
                ->create();
        }
    }

    private function visit(User $user): TestResponse
    {
        return $this->actingAs($user)->get(route('newsletters.index'))->assertOk();
    }

    /**
     * @param  array<int, array<string, int|float|null>>  $expected  The metrics for each newsletter id.
     */
    private function assertMetrics(User $user, array $expected): void
    {
        $this->visit($user)->assertInertia(fn (Assert $page) => $page
            ->loadDeferredProps(fn (Assert $reload) => $reload->where('metrics', $expected)));
    }

    /**
     * @param  array<int, int>  $expected  The number of sent mails for each newsletter id.
     */
    private function assertSentCounts(User $user, array $expected): void
    {
        $this->visit($user)->assertInertia(fn (Assert $page) => $page
            ->loadDeferredProps(fn (Assert $reload) => $reload->where(
                'metrics',
                fn ($metrics): bool => collect($metrics)->map(fn (array $row): int => $row['sent'])->sortKeys()->all() === $expected,
            )));
    }

    /**
     * @return list<string>
     */
    private function queriesDuring(Closure $callback): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $callback();
        DB::disableQueryLog();

        return array_column(DB::getQueryLog(), 'query');
    }

    /**
     * @param  list<string>  $queries
     * @return list<string> The queries that read the table.
     */
    private function readsOf(string $table, array $queries): array
    {
        return array_values(preg_grep('/(from|join) [`"]'.$table.'[`"]/i', $queries));
    }
}

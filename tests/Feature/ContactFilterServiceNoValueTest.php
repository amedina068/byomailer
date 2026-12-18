<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\ContactMail;
use App\Models\EmailCredential;
use App\Models\MailList;
use App\Models\Newsletter;
use App\Models\Segment;
use App\Models\Sequence;
use App\Models\SequenceStep;
use App\Models\Tag;
use App\Models\Topic;
use App\Models\User;
use App\Services\ContactFilterService;
use App\Services\NewsletterScheduleService;
use App\Services\SequenceStepScheduler;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Carbon;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A stored filter with no usable value must match no contact. Before the
 * fix, such a filter added no constraint, so it matched the whole audience.
 * New writes are refused, but old stored filters and direct database edits
 * still reach the send paths (B-034).
 */
class ContactFilterServiceNoValueTest extends TestCase
{
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_a_stored_newsletter_with_an_empty_list_filter_gets_no_recipient(): void
    {
        Contact::factory()->for($this->user)->count(2)->create();
        $newsletter = Newsletter::factory()->for($this->user)->create([
            'filters' => [['connector' => 'and', 'category' => 'lists', 'mode' => 'any', 'values' => []]],
        ]);
        $this->actingAsTenant($this->user->client_id);
        $service = app(ContactFilterService::class);

        $this->assertSame(0, app(NewsletterScheduleService::class)->recipientCount($this->user, $newsletter));
        $this->assertSame([], $service->newsletterRecipientsQuery($this->user->client_id, $newsletter->filters, $newsletter)->pluck('id')->all());
    }

    /**
     * @return array<string, array{string, string, array<int, mixed>}>
     */
    public static function filtersWithNoUsableValue(): array
    {
        $unusable = [
            'tags' => ['', null, 0],
            'lists' => ['abc', 0, -3, null],
            'topics' => ['abc', 0, -3, null],
            'attributes' => [['key' => ''], ['operator' => 'equals', 'value' => 'pro'], 'plan'],
            'location' => ['', 5, null],
        ];
        $modes = [
            'tags' => ['any', 'all', 'none'],
            'lists' => ['any', 'all', 'none'],
            'topics' => ['any', 'all', 'none'],
            'attributes' => ['any', 'all', 'none'],
            'location' => ['any', 'none'],
        ];

        $cases = [];

        foreach ($modes as $category => $categoryModes) {
            foreach ($categoryModes as $mode) {
                $cases["{$category} {$mode} with no value"] = [$category, $mode, []];
                $cases["{$category} {$mode} with only unusable values"] = [$category, $mode, $unusable[$category]];
            }
        }

        return $cases;
    }

    /**
     * @param  array<int, mixed>  $values
     */
    #[DataProvider('filtersWithNoUsableValue')]
    public function test_a_filter_with_no_usable_value_matches_no_contact(string $category, string $mode, array $values): void
    {
        $contact = Contact::factory()->for($this->user)->inCountry('US')->create(['extra_attributes' => ['plan' => 'pro']]);
        Contact::factory()->for($this->user)->create();
        $this->actingAsTenant($this->user->client_id);
        $service = app(ContactFilterService::class);
        $filters = [['connector' => 'and', 'category' => $category, 'mode' => $mode, 'field' => 'country', 'values' => $values]];

        $this->assertSame(0, $service->recipientCount($this->user->client_id, $filters));
        $this->assertSame(0, $service->segmentContactsQuery($this->user->client_id, $filters)->count());
        $this->assertFalse($service->contactMatchesFilters($contact, $filters));
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function unreadableDates(): array
    {
        return [
            'after an empty date' => ['after', ['date' => '']],
            'before a word' => ['before', ['date' => 'abc']],
            'before a date that does not exist' => ['before', ['date' => '2026-02-30']],
            'after a date in another format' => ['after', ['date' => '01/02/2020']],
            'before no date' => ['before', []],
            'between an empty start' => ['between', ['from' => '', 'to' => '2099-01-01']],
            'between an empty end' => ['between', ['from' => '2000-01-01', 'to' => '']],
            'between two empty dates' => ['between', ['from' => '', 'to' => '']],
            'between a word end' => ['between', ['from' => '2000-01-01', 'to' => 'abc']],
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    #[DataProvider('unreadableDates')]
    public function test_a_date_filter_with_an_unreadable_date_matches_no_contact(string $operator, array $values): void
    {
        $this->assertNoContactMatches(['category' => 'date', 'operator' => $operator, 'values' => $values]);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function nonScalarValues(): array
    {
        return [
            'tags with an array tag' => [['category' => 'tags', 'mode' => 'any', 'values' => [['vip']]]],
            'tags with a string instead of a list' => [['category' => 'tags', 'mode' => 'any', 'values' => 'vip']],
            'lists with an array id' => [['category' => 'lists', 'mode' => 'any', 'values' => [[1]]]],
            'topics with an array id' => [['category' => 'topics', 'mode' => 'any', 'values' => [[1]]]],
            'attributes with an array value' => [['category' => 'attributes', 'mode' => 'all', 'values' => [['key' => 'plan', 'operator' => 'equals', 'value' => ['pro']]]]],
            'attributes with an array key' => [['category' => 'attributes', 'mode' => 'all', 'values' => [['key' => ['plan'], 'operator' => 'is_set']]]],
            'location with an array country' => [['category' => 'location', 'field' => 'country', 'mode' => 'any', 'values' => [['US']]]],
            'location with a string instead of a list' => [['category' => 'location', 'field' => 'country', 'mode' => 'any', 'values' => 'US']],
            'date with a string instead of a map' => [['category' => 'date', 'operator' => 'in_last', 'values' => '30']],
            'date with an array date' => [['category' => 'date', 'operator' => 'before', 'values' => ['date' => ['2099-01-01']]]],
            'engagement with a string instead of a map' => [['category' => 'engagement', 'operator' => 'not_opened', 'values' => 'ever']],
            'engagement with an array newsletter id' => [['category' => 'engagement', 'operator' => 'not_opened', 'values' => ['newsletter_id' => [1]]]],
        ];
    }

    /**
     * @param  array<string, mixed>  $filter
     */
    #[DataProvider('nonScalarValues')]
    public function test_a_filter_with_a_value_of_the_wrong_type_matches_no_contact(array $filter): void
    {
        Tag::factory()->for($this->user)->create(['name' => 'vip']);

        $this->assertNoContactMatches($filter);
    }

    public function test_a_date_filter_with_readable_dates_keeps_its_audience(): void
    {
        $contact = Contact::factory()->for($this->user)->create();

        $this->assertMatches([$contact->id], ['category' => 'date', 'operator' => 'before', 'values' => ['date' => '2099-01-01']]);
        $this->assertMatches([$contact->id], ['category' => 'date', 'operator' => 'after', 'values' => ['date' => '2000-01-01']]);
        $this->assertMatches([$contact->id], ['category' => 'date', 'operator' => 'between', 'values' => ['from' => '2000-01-01', 'to' => '2099-01-01']]);
    }

    public function test_a_tag_filter_drops_unusable_values_only_in_mode_any(): void
    {
        $vip = Tag::factory()->for($this->user)->create(['name' => 'vip']);
        $tagged = Contact::factory()->for($this->user)->create();
        $tagged->tags()->attach($vip);
        $other = Contact::factory()->for($this->user)->create();

        $this->assertMatches([$tagged->id], ['category' => 'tags', 'mode' => 'any', 'values' => ['vip', '', null]]);
        $this->assertMatches([], ['category' => 'tags', 'mode' => 'all', 'values' => ['vip', '0']]);
        $this->assertMatches([], ['category' => 'tags', 'mode' => 'none', 'values' => ['vip', '']]);
        $this->assertMatches([$other->id], ['category' => 'tags', 'mode' => 'none', 'values' => ['vip']]);
    }

    public function test_a_list_filter_drops_unusable_values_only_in_mode_any(): void
    {
        $list = MailList::factory()->for($this->user)->create();
        $member = Contact::factory()->for($this->user)->create();
        $member->lists()->attach($list);
        $other = Contact::factory()->for($this->user)->create();

        $this->assertMatches([$member->id], ['category' => 'lists', 'mode' => 'any', 'values' => [$list->id, 'abc']]);
        $this->assertMatches([], ['category' => 'lists', 'mode' => 'all', 'values' => [(string) $list->id, 'abc']]);
        $this->assertMatches([], ['category' => 'lists', 'mode' => 'none', 'values' => [$list->id, 0]]);
        $this->assertMatches([$other->id], ['category' => 'lists', 'mode' => 'none', 'values' => [$list->id]]);
    }

    public function test_a_topic_filter_drops_unusable_values_only_in_mode_any(): void
    {
        $topic = Topic::factory()->for($this->user)->create();
        $subscriber = Contact::factory()->for($this->user)->create();
        $subscriber->topics()->attach($topic, ['subscribed_at' => now()]);
        $other = Contact::factory()->for($this->user)->create();

        $this->assertMatches([$subscriber->id], ['category' => 'topics', 'mode' => 'any', 'values' => [$topic->id, 'abc']]);
        $this->assertMatches([], ['category' => 'topics', 'mode' => 'all', 'values' => [$topic->id, -3]]);
        $this->assertMatches([], ['category' => 'topics', 'mode' => 'none', 'values' => [$topic->id, 0]]);
        $this->assertMatches([$other->id], ['category' => 'topics', 'mode' => 'none', 'values' => [$topic->id]]);
    }

    public function test_an_attribute_filter_drops_unusable_values_only_in_mode_any(): void
    {
        $pro = Contact::factory()->for($this->user)->create(['extra_attributes' => ['plan' => 'pro']]);
        $free = Contact::factory()->for($this->user)->create(['extra_attributes' => ['plan' => 'free']]);
        $noPlan = Contact::factory()->for($this->user)->create();
        $proCondition = ['key' => 'plan', 'operator' => 'equals', 'value' => 'pro'];
        $values = [$proCondition, ['key' => ''], 'plan'];

        $this->assertMatches([$pro->id], ['category' => 'attributes', 'mode' => 'any', 'values' => $values]);
        $this->assertMatches([], ['category' => 'attributes', 'mode' => 'all', 'values' => $values]);
        $this->assertMatches([], ['category' => 'attributes', 'mode' => 'none', 'values' => $values]);
        $this->assertMatches([$free->id, $noPlan->id], ['category' => 'attributes', 'mode' => 'none', 'values' => [$proCondition]]);
    }

    public function test_a_location_filter_drops_unusable_values_only_in_mode_any(): void
    {
        $mexico = Contact::factory()->for($this->user)->inCountry('MX')->create();
        $usa = Contact::factory()->for($this->user)->inCountry('US')->create();
        $noCountry = Contact::factory()->for($this->user)->create();

        $this->assertMatches([$mexico->id], ['category' => 'location', 'field' => 'country', 'mode' => 'any', 'values' => ['MX', '', 5]]);
        $this->assertMatches([], ['category' => 'location', 'field' => 'country', 'mode' => 'none', 'values' => ['MX', '']]);
        $this->assertMatches([$usa->id, $noCountry->id], ['category' => 'location', 'field' => 'country', 'mode' => 'none', 'values' => ['MX']]);
    }

    public function test_a_stored_segment_with_an_empty_filter_gives_no_contact(): void
    {
        Contact::factory()->for($this->user)->count(2)->create();
        $segment = Segment::factory()->withFilters([
            ['connector' => 'and', 'category' => 'tags', 'mode' => 'any', 'values' => []],
        ])->create(['client_id' => $this->user->client_id]);
        $newsletter = Newsletter::factory()->for($this->user)->create(['filters' => [], 'segment_id' => $segment->id]);
        $this->actingAsTenant($this->user->client_id);

        $this->assertSame(0, app(ContactFilterService::class)->segmentContactsQuery($segment->client_id, $segment->filters)->count());
        $this->assertSame(0, app(NewsletterScheduleService::class)->recipientCount($this->user, $newsletter));
    }

    public function test_the_sequence_cron_skips_a_contact_when_the_sequence_filter_has_no_usable_value(): void
    {
        [$sequence, $step] = $this->liveSequenceWithStep();
        $contact = $this->enrolledContact($sequence);
        $sequence->update(['filters' => [['connector' => 'and', 'category' => 'lists', 'mode' => 'any', 'values' => ['abc']]]]);

        $this->expectNoMailSent();

        $this->artisan('contact-mails:send-due-sequence-steps')->assertExitCode(0);

        $mail = $this->mailFor($contact, $step);
        $this->assertSame('skipped', $mail->status);
        $this->assertSame(SequenceStepScheduler::FILTER_EXIT_REASON, $mail->failure_reason);
    }

    public function test_the_sequence_cron_skips_a_step_whose_filter_has_no_value(): void
    {
        [$sequence, $step] = $this->liveSequenceWithStep([['connector' => 'and', 'category' => 'topics', 'mode' => 'any', 'values' => []]]);
        $contact = $this->enrolledContact($sequence);

        $this->expectNoMailSent();

        $this->artisan('contact-mails:send-due-sequence-steps')->assertExitCode(0);

        $this->assertSame('skipped', $this->mailFor($contact, $step)->status);
    }

    /**
     * @param  array<int, int>  $expectedIds
     * @param  array<string, mixed>  $filter
     */
    private function assertMatches(array $expectedIds, array $filter): void
    {
        $this->actingAsTenant($this->user->client_id);

        $ids = app(ContactFilterService::class)
            ->newsletterRecipientsQuery($this->user->client_id, [['connector' => 'and', ...$filter]])
            ->pluck('id')
            ->all();

        $this->assertEqualsCanonicalizing($expectedIds, $ids);
    }

    /**
     * Two contacts exist with the country US, the attribute plan "pro" and
     * every tag of the client. The filter must match neither of them,
     * through the recipients query, a segment and the single contact check.
     *
     * @param  array<string, mixed>  $filter
     */
    private function assertNoContactMatches(array $filter): void
    {
        $contacts = Contact::factory()->for($this->user)->inCountry('US')->count(2)->create(['extra_attributes' => ['plan' => 'pro']]);
        $contacts->each(fn (Contact $contact) => $contact->tags()->attach(Tag::withoutGlobalScopes()->where('client_id', $this->user->client_id)->pluck('id')));
        $contact = $contacts->first();
        $this->actingAsTenant($this->user->client_id);
        $service = app(ContactFilterService::class);
        $filters = [['connector' => 'and', ...$filter]];

        $this->assertSame(0, $service->recipientCount($this->user->client_id, $filters));
        $this->assertSame(0, $service->segmentContactsQuery($this->user->client_id, $filters)->count());
        $this->assertFalse($service->contactMatchesFilters($contact, $filters));
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $stepFilters
     * @return array{Sequence, SequenceStep}
     */
    private function liveSequenceWithStep(?array $stepFilters = null): array
    {
        Carbon::setTestNow(Carbon::parse('2026-01-15 10:00:00'));
        $this->withoutSesSendingLimit();
        EmailCredential::factory()->for($this->user)->create();

        $sequence = Sequence::factory()->for($this->user)->create(['status' => 'live']);
        $step = SequenceStep::factory()->for($sequence)->create([
            'delay_days' => 0,
            'delay_type' => 'days',
            'status' => 'live',
            'filters' => $stepFilters,
        ]);

        return [$sequence, $step];
    }

    private function enrolledContact(Sequence $sequence): Contact
    {
        $contact = Contact::factory()->for($this->user)->create();
        Tenant::run($this->user->client_id, fn () => $contact->syncSequences([$sequence->id], true));

        return $contact;
    }

    private function mailFor(Contact $contact, SequenceStep $step): ContactMail
    {
        return ContactMail::withoutGlobalScopes()
            ->where('contact_id', $contact->id)
            ->where('mailable_type', SequenceStep::class)
            ->where('mailable_id', $step->id)
            ->firstOrFail();
    }

    private function expectNoMailSent(): void
    {
        $mailManager = Mockery::mock(MailManager::class);
        $mailManager->shouldNotReceive('build');
        $this->app->instance(MailManager::class, $mailManager);
    }
}

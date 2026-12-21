<?php

namespace Tests\Feature;

use App\Jobs\ProcessContactImportBatchJob;
use App\Models\Contact;
use App\Models\ContactImport;
use App\Models\ContactMail;
use App\Models\MailList;
use App\Models\Message;
use App\Models\Newsletter;
use App\Models\Segment;
use App\Models\Tag;
use App\Models\Topic;
use App\Models\User;
use App\Services\ContactFilterService;
use App\Services\ContentConditionEvaluator;
use App\Support\ContentConditions;
use App\Support\ContentConditions\ConditionValue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Laravel\Sanctum\Sanctum;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/**
 * T-032: the evaluator decides which sections each contact sees, fails
 * closed, and stays inside one client. T-033: nothing can spoof a result.
 */
class ContentConditionEvaluatorTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->actingAsTenant($this->user->client_id);
    }

    public function test_a_message_with_no_section_runs_no_query(): void
    {
        $message = $this->message('<p>Hi {{ name }}</p>');

        foreach ([1, 50] as $count) {
            $contacts = Contact::factory()->count($count)->for($this->user)->create();

            [$result, $queries] = $this->evaluate($message, $contacts);

            $this->assertSame([], $result);
            $this->assertSame(0, $queries, "queries for {$count} contacts");
        }
    }

    /**
     * Each distinct condition runs one query for all the contacts. The
     * references load one time: one query for the tags, one for the lists
     * and one for the segment.
     */
    public function test_three_distinct_conditions_run_one_query_each_plus_the_reference_loads(): void
    {
        $vip = Tag::factory()->for($this->user)->create(['name' => 'vip']);
        $list = MailList::factory()->for($this->user)->create(['opt_in_enabled' => false]);
        $segment = Segment::factory()->create(['client_id' => $this->user->client_id, 'filters' => [
            ['connector' => 'and', 'category' => 'attributes', 'mode' => 'all', 'values' => [['key' => 'plan', 'operator' => 'equals', 'value' => 'pro']]],
        ]]);
        $tags = [self::filter('tags', 'any', ['vip'])];
        $lists = [self::filter('lists', 'any', [$list->id])];
        $bySegment = ['segment_id' => $segment->id];
        $message = $this->message(self::section($tags).self::section($lists).self::section($bySegment).self::section($tags));

        $contacts = Contact::factory()->count(50)->for($this->user)->create();
        $contacts[0]->tags()->attach($vip);
        $contacts[1]->lists()->attach($list);
        $contacts[2]->update(['extra_attributes' => ['plan' => 'pro']]);

        [$result, $queries] = $this->evaluate($message, $contacts);

        $this->assertSame(3 + 3, $queries, '3 filter queries, plus the tag, list and segment loads');
        $this->assertCount(50, $result);
        $this->assertSame([self::key($tags) => true, self::key($lists) => false, self::key($bySegment) => false], $result[$contacts[0]->id]);
        $this->assertSame([self::key($tags) => false, self::key($lists) => true, self::key($bySegment) => false], $result[$contacts[1]->id]);
        $this->assertSame([self::key($tags) => false, self::key($lists) => false, self::key($bySegment) => true], $result[$contacts[2]->id]);
        $this->assertSame([false, false, false], array_values($result[$contacts[3]->id]));
    }

    /**
     * Old blocks skip the save rule, so a condition can name a tag that does
     * not exist. "any" ignores it. "all" and "none" match nobody.
     */
    public function test_a_missing_tag_fails_closed_in_each_mode(): void
    {
        $vip = Tag::factory()->for($this->user)->create(['name' => 'vip']);
        $member = Contact::factory()->for($this->user)->create();
        $member->tags()->attach($vip);
        $other = Contact::factory()->for($this->user)->create();

        $this->assertMatches([$member], [self::filter('tags', 'any', ['vip', 'ghost'])], [$member, $other]);
        $this->assertMatches([], [self::filter('tags', 'any', ['ghost'])], [$member, $other]);
        $this->assertMatches([], [self::filter('tags', 'all', ['vip', 'ghost'])], [$member, $other]);
        $this->assertMatches([], [self::filter('tags', 'none', ['ghost'])], [$member, $other]);
    }

    /**
     * B-035: the save rule and the editor match tag names without case. The
     * evaluator reads each name as the stored tag, so "VIP" matches the tag
     * "vip" on each database engine.
     */
    public function test_a_tag_name_matches_without_case_in_each_mode(): void
    {
        $vip = Tag::factory()->for($this->user)->create(['name' => 'vip']);
        $member = Contact::factory()->for($this->user)->create();
        $member->tags()->attach($vip);
        $other = Contact::factory()->for($this->user)->create();

        $this->assertMatches([$member], [self::filter('tags', 'any', ['VIP'])], [$member, $other]);
        $this->assertMatches([$member], [self::filter('tags', 'all', [' Vip '])], [$member, $other]);
        $this->assertMatches([$other], [self::filter('tags', 'none', ['VIP'])], [$member, $other]);
    }

    public function test_mode_none_keeps_contacts_with_no_tag(): void
    {
        $vip = Tag::factory()->for($this->user)->create(['name' => 'vip']);
        $member = Contact::factory()->for($this->user)->create();
        $member->tags()->attach($vip);
        $noTags = Contact::factory()->for($this->user)->create();

        $this->assertMatches([$noTags], [self::filter('tags', 'none', ['vip'])], [$member, $noTags]);
    }

    public function test_a_missing_a_foreign_and_an_archived_segment_match_nobody(): void
    {
        $contact = Contact::factory()->for($this->user)->create();
        $everyone = [['connector' => 'and', 'category' => 'date', 'operator' => 'in_last', 'values' => ['days' => 30]]];
        $foreign = Segment::factory()->create(['filters' => $everyone]);
        $archived = Segment::factory()->create(['client_id' => $this->user->client_id, 'filters' => $everyone, 'archived_at' => now()]);
        $active = Segment::factory()->create(['client_id' => $this->user->client_id, 'filters' => $everyone]);

        $this->assertMatches([$contact], ['segment_id' => $active->id], [$contact]);

        foreach ([$foreign->id, $archived->id, $active->id + 100] as $segmentId) {
            $this->assertMatches([], ['segment_id' => $segmentId], [$contact]);
        }
    }

    /**
     * An audience segment with no filters matches each contact. A section
     * must not show to everyone by accident, so an empty filter list
     * matches nobody. An old block can hold an empty condition: it has no
     * valid key, so compile hides it and the evaluator never reads it.
     */
    public function test_an_empty_filter_list_matches_nobody(): void
    {
        $contact = Contact::factory()->for($this->user)->create();
        $empty = Segment::factory()->create(['client_id' => $this->user->client_id, 'filters' => []]);

        $this->assertMatches([], ['segment_id' => $empty->id], [$contact]);

        $html = '<p>Hi</p><div data-bm-condition="[]"><p>Hidden text</p></div>';
        $message = $this->message($html);
        $this->assertNull(ContentConditions::parse($html)['sections'][0]['key']);
        $this->assertSame([$contact->id => []], app(ContentConditionEvaluator::class)->forContacts($message, new Collection([$contact])));
        $this->assertSame('<p>Hi</p>', $message->render($html, $message->resolveTemplateData($contact, new ContactMail)));
    }

    /**
     * A segment filter passes the same checks as a section filter: an
     * unusable value cannot widen the segment to every contact. Date and
     * location filters of a segment keep their meaning.
     */
    public function test_segment_filters_pass_the_same_value_checks(): void
    {
        $vip = Tag::factory()->for($this->user)->create(['name' => 'vip']);
        $member = Contact::factory()->for($this->user)->create(['country' => 'MX']);
        $member->tags()->attach($vip);
        $other = Contact::factory()->for($this->user)->create(['country' => 'US']);
        $segment = fn (array $filters): array => ['segment_id' => Segment::factory()->create(['client_id' => $this->user->client_id, 'filters' => $filters])->id];

        $this->assertMatches([], $segment([self::filter('lists', 'any', ['abc'])]), [$member, $other]);
        $this->assertMatches([], $segment([self::filter('tags', 'all', ['vip', 'ghost'])]), [$member, $other]);
        $this->assertMatches([$member], $segment([self::filter('tags', 'any', ['vip', 'ghost'])]), [$member, $other]);
        $this->assertMatches([$member], $segment([['connector' => 'and', 'category' => 'location', 'field' => 'country', 'mode' => 'any', 'values' => ['MX']]]), [$member, $other]);
        $this->assertMatches([], $segment([['connector' => 'and', 'category' => 'location', 'field' => 'country', 'mode' => 'any', 'values' => ['', 5]]]), [$member, $other]);
        $this->assertMatches([$member, $other], $segment([['connector' => 'and', 'category' => 'date', 'operator' => 'in_last', 'values' => ['days' => 30]]]), [$member, $other]);
    }

    /**
     * A section and an audience share one keep rule. The same stored
     * filters give the same contacts in the evaluator and in the audience
     * builder, also with unusable values in each mode.
     */
    public function test_the_evaluator_and_the_audience_builder_agree_on_the_same_stored_filters(): void
    {
        $vip = Tag::factory()->for($this->user)->create(['name' => 'vip']);
        $list = MailList::factory()->for($this->user)->create(['opt_in_enabled' => false]);
        $pro = Contact::factory()->for($this->user)->create(['extra_attributes' => ['plan' => 'pro']]);
        $pro->tags()->attach($vip);
        $pro->lists()->attach($list);
        $free = Contact::factory()->for($this->user)->create(['extra_attributes' => ['plan' => 'free']]);
        $contacts = [$pro, $free];
        $plan = fn (string $value): array => ['key' => 'plan', 'operator' => 'equals', 'value' => $value];

        foreach ([
            [self::filter('attributes', 'any', [$plan('pro'), ['key' => ''], 7])],
            [self::filter('attributes', 'all', [$plan('pro'), ['key' => 'plan', 'value' => ['pro']]])],
            [self::filter('attributes', 'none', [$plan('pro')])],
            [self::filter('attributes', 'none', [$plan('pro'), null])],
            [self::filter('tags', 'any', ['vip', 'ghost'])],
            [self::filter('tags', 'all', ['vip', 'ghost'])],
            [self::filter('tags', 'none', ['vip'])],
            [self::filter('lists', 'any', [$list->id, 'abc'])],
            [self::filter('lists', 'none', [$list->id, 'abc'])],
            [self::filter('lists', 'all', [])],
        ] as $condition) {
            $audience = app(ContactFilterService::class)
                ->applyFiltersToQuery(Contact::query()->whereKey(array_map(fn (Contact $contact): int => $contact->id, $contacts)), $condition)
                ->orderBy('id')
                ->get()
                ->all();

            $this->assertMatches($audience, $condition, $contacts);
        }
    }

    public function test_a_foreign_list_and_topic_match_nobody(): void
    {
        $otherUser = User::factory()->create();
        $foreignList = MailList::factory()->for($otherUser)->create(['opt_in_enabled' => false]);
        $foreignTopic = Topic::factory()->for($otherUser)->create();
        $contact = Contact::factory()->for($this->user)->create();

        $this->assertMatches([], [self::filter('lists', 'any', [$foreignList->id])], [$contact]);
        $this->assertMatches([], [self::filter('lists', 'none', [$foreignList->id])], [$contact]);
        $this->assertMatches([], [self::filter('topics', 'none', [$foreignTopic->id])], [$contact]);
    }

    /**
     * Old blocks skip the save rule. A filter value of any JSON type gives
     * no error, and a filter with no usable value matches nobody.
     */
    public function test_values_of_any_type_give_no_error_and_an_empty_filter_matches_nobody(): void
    {
        Exceptions::fake();
        Tag::factory()->for($this->user)->create(['name' => 'vip']);
        $contact = Contact::factory()->for($this->user)->create(['extra_attributes' => ['plan' => 'pro']]);
        $long = str_repeat('x', 4096);

        foreach ([
            [self::filter('tags', 'any', [])],
            [self::filter('tags', 'any', [['vip'], 5, null, true, $long])],
            [self::filter('lists', 'any', ['abc', [1], null, false])],
            [self::filter('topics', 'all', [1.5, $long])],
            [self::filter('attributes', 'any', [])],
            [self::filter('attributes', 'all', [['key' => ['plan'], 'value' => 'pro'], 7, null])],
            [self::filter('attributes', 'any', [['key' => 'plan', 'operator' => 'equals', 'value' => ['pro']]])],
            [self::filter('attributes', 'any', [['key' => 'plan', 'operator' => 'contains', 'value' => $long]])],
        ] as $condition) {
            $this->assertMatches([], $condition, [$contact]);
        }

        Exceptions::assertNothingReported();

        // A 10 KB value does not pass the condition check, so compile hides
        // the section and the evaluator never reads it.
        $tooLong = self::section([self::filter('tags', 'any', [str_repeat('x', 10240)])]);
        $this->assertNull(ContentConditions::parse($tooLong)['sections'][0]['key']);
        $this->assertSame([$contact->id => []], app(ContentConditionEvaluator::class)->forContacts($this->message($tooLong), new Collection([$contact])));
    }

    /**
     * A section can use only the categories that the evaluator reads as
     * value lists. The editor offers the same four. A location, date or
     * engagement filter in a section has no key, so compile hides it and
     * the evaluator never reads it. Segments can use each category.
     */
    public function test_a_section_cannot_use_a_location_date_or_engagement_filter(): void
    {
        $this->assertSame(['attributes', 'tags', 'lists', 'topics'], ConditionValue::CATEGORIES);
        $contact = Contact::factory()->for($this->user)->create(['country' => 'MX']);

        foreach ([
            'location' => ['connector' => 'and', 'category' => 'location', 'field' => 'country', 'mode' => 'any', 'values' => ['MX']],
            'date' => ['connector' => 'and', 'category' => 'date', 'operator' => 'in_last', 'values' => ['days' => 30]],
            'engagement' => ['connector' => 'and', 'category' => 'engagement', 'operator' => 'opened', 'values' => ['within' => 'ever']],
        ] as $category => $filter) {
            $section = ContentConditions::parse(self::section([$filter]))['sections'][0];

            $this->assertNull($section['key']);
            $this->assertSame("Section 1: the category \"{$category}\" cannot be used in a condition.", $section['error']);
            $this->assertSame([$contact->id => []], app(ContentConditionEvaluator::class)->forContacts($this->message(self::section([$filter])), new Collection([$contact])));
        }
    }

    /**
     * A message with no client has no tenant to check references in. Each
     * section is hidden, and the evaluator runs no query and does not throw.
     */
    public function test_a_message_with_no_client_hides_each_section(): void
    {
        $vip = Tag::factory()->for($this->user)->create(['name' => 'vip']);
        $member = Contact::factory()->for($this->user)->create();
        $member->tags()->attach($vip);
        $condition = [self::filter('tags', 'any', ['vip'])];
        $message = $this->message(self::section($condition));
        $message->client_id = null;

        [$result, $queries] = $this->evaluate($message, new Collection([$member]));

        $this->assertSame([$member->id => [self::key($condition) => false]], $result);
        $this->assertSame(0, $queries);
    }

    public function test_a_query_error_hides_the_section_and_is_reported(): void
    {
        Exceptions::fake();
        $filters = Mockery::mock(ContactFilterService::class);
        $filters->shouldReceive('applyFiltersToQuery')->andThrow(new RuntimeException('database gone'));
        $this->app->instance(ContactFilterService::class, $filters);
        $contact = Contact::factory()->for($this->user)->create();

        $this->assertMatches([], [self::filter('attributes', 'all', [['key' => 'plan', 'operator' => 'is_not_set']])], [$contact]);

        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_two_teammates_of_one_client_get_the_same_result(): void
    {
        $teammate = User::factory()->create(['client_id' => $this->user->client_id]);
        $vip = Tag::factory()->for($this->user)->create(['name' => 'vip']);
        $member = Contact::factory()->for($teammate)->create();
        $member->tags()->attach($vip);
        $other = Contact::factory()->for($this->user)->create();
        $condition = [self::filter('tags', 'any', ['vip'])];

        $this->actingAs($this->user);
        $first = $this->resultFor($condition, [$member, $other]);
        $this->actingAs($teammate);
        $second = $this->resultFor($condition, [$member, $other]);

        $this->assertSame($first, $second);
        $this->assertSame([$member->id => [self::key($condition) => true], $other->id => [self::key($condition) => false]], $first);
    }

    public function test_two_clients_with_the_same_tag_name_never_cross_match(): void
    {
        $otherUser = User::factory()->create();
        $otherVip = Tag::factory()->for($otherUser)->create(['name' => 'vip']);
        $foreignMember = Contact::factory()->for($otherUser)->create();
        $foreignMember->tags()->attach($otherVip);
        Tag::factory()->for($this->user)->create(['name' => 'vip']);
        $ownContact = Contact::factory()->for($this->user)->create();
        $ownContact->tags()->attach($otherVip);

        $this->assertMatches([], [self::filter('tags', 'any', ['vip'])], [$ownContact, $foreignMember]);
    }

    /**
     * T-033 (B-007): no contact value and no author value can stand in for
     * the result of a condition. The test reads the send data of one
     * contact, as each single send does.
     */
    public function test_contact_attributes_in_the_condition_namespace_do_not_show_a_section(): void
    {
        $condition = [self::filter('tags', 'any', ['vip'])];
        $spoof = ['bm_condition' => true, 'bm_condition.'.self::key($condition) => true, 'bm_condition_x' => true];
        Tag::factory()->for($this->user)->create(['name' => 'vip']);
        $list = MailList::factory()->for($this->user)->create();

        Sanctum::actingAs($this->user, ['*']);
        $this->postJson("/api/v1/lists/{$list->id}/contacts", ['email' => 'api@example.com', ...$spoof])->assertCreated();
        $import = ContactImport::factory()->processing()->for($this->user)->for($list, 'mailList')->create(['total_count' => 1]);
        [$job] = (new ProcessContactImportBatchJob($this->user, $list, $import, [['email' => 'import@example.com', 'name' => 'Imported', 'tags' => '', 'attributes' => array_map(fn (bool $value): string => '1', $spoof)]]))->withFakeBatch();
        app()->call([$job, 'handle']);

        $contacts = [
            Contact::factory()->for($this->user)->create(['extra_attributes' => $spoof]),
            Contact::query()->where('email', 'api@example.com')->sole(),
            Contact::query()->where('email', 'import@example.com')->sole(),
        ];

        foreach ($contacts as $contact) {
            $this->assertArrayHasKey('bm_condition_x', $contact->extra_attributes ?? []);
            $this->assertSame('<p>Hi</p>', $this->sendHtml('<p>Hi</p>'.self::section($condition), $contact));
        }
    }

    /**
     * T-033 v11: an author default for a bm_condition key is dropped, and
     * the result of the send is written last.
     */
    public function test_an_author_default_in_the_condition_namespace_does_not_show_a_section(): void
    {
        $condition = [self::filter('tags', 'any', ['vip'])];
        $html = '<p>Hi</p>'.self::section($condition);
        $message = $this->message($html);
        $contact = Contact::factory()->for($this->user)->create();
        $defaults = ['bm_condition' => '1', 'bm_condition.'.self::key($condition) => '1'];

        $data = $message->resolveTemplateData($contact, new ContactMail, $defaults, $defaults);

        $this->assertSame([self::key($condition) => false], $data['bm_condition']);
        $this->assertArrayNotHasKey('bm_condition.'.self::key($condition), $data);
        $this->assertSame('<p>Hi</p>', $message->render($html, $data));
    }

    /**
     * The render writes the result of the send last, so a flat key in the
     * same namespace cannot add or change a result.
     */
    public function test_the_result_of_the_send_wins_over_a_flat_key_in_the_render_data(): void
    {
        $condition = [self::filter('tags', 'any', ['vip'])];
        $html = '<p>Hi</p>'.self::section($condition);
        $message = $this->message($html);
        $key = self::key($condition);

        $this->assertSame('<p>Hi</p>', $message->render($html, ['bm_condition.'.$key => '1']));
        $this->assertSame('<p>Hi</p>', $message->render($html, ['bm_condition.'.$key => '1', 'bm_condition' => [$key => false]]));
        $this->assertSame('<p>Hi</p><p>Hidden text</p>', $message->render($html, ['bm_condition.'.$key => '', 'bm_condition' => [$key => true]]));
    }

    public function test_a_vip_sees_the_section_in_a_single_send(): void
    {
        $vip = Tag::factory()->for($this->user)->create(['name' => 'vip']);
        $member = Contact::factory()->for($this->user)->create();
        $member->tags()->attach($vip);
        $html = '<p>Hi</p>'.self::section([self::filter('tags', 'any', ['vip'])]);

        $this->assertSame('<p>Hi</p><p>Hidden text</p>', $this->sendHtml($html, $member));
        $this->assertSame('<p>Hi</p>', $this->sendHtml($html, Contact::factory()->for($this->user)->create()));
    }

    private function sendHtml(string $html, Contact $contact): string
    {
        $message = $this->message($html);

        return $message->render($html, $message->resolveTemplateData($contact, new ContactMail));
    }

    /**
     * @param  list<Contact>  $expected
     * @param  array<array-key, mixed>  $condition
     * @param  list<Contact>  $contacts
     */
    private function assertMatches(array $expected, array $condition, array $contacts): void
    {
        $matched = array_keys(array_filter(
            $this->resultFor($condition, $contacts),
            fn (array $row): bool => $row[self::key($condition)],
        ));

        $this->assertSame(array_map(fn (Contact $contact): int => $contact->id, $expected), $matched, (string) json_encode($condition));
    }

    /**
     * @param  array<array-key, mixed>  $condition
     * @param  list<Contact>  $contacts
     * @return array<int, array<string, bool>>
     */
    private function resultFor(array $condition, array $contacts): array
    {
        return app(ContentConditionEvaluator::class)->forContacts($this->message(self::section($condition)), new Collection($contacts));
    }

    /**
     * @param  Collection<int, Contact>  $contacts
     * @return array{array<int, array<string, bool>>, int}
     */
    private function evaluate(Message $message, Collection $contacts): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $result = app(ContentConditionEvaluator::class)->forContacts($message, $contacts);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$result, $queries];
    }

    private function message(string $html): Message
    {
        $newsletter = Newsletter::factory()->for($this->user)->create();
        $newsletter->message()->update(['html_content' => $html]);

        return $newsletter->message()->firstOrFail();
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<string, mixed>
     */
    private static function filter(string $category, string $mode, array $values): array
    {
        return ['connector' => 'and', 'category' => $category, 'mode' => $mode, 'values' => $values];
    }

    /**
     * @param  array<array-key, mixed>  $condition
     */
    private static function section(array $condition): string
    {
        return '<div data-bm-condition="'.htmlspecialchars((string) json_encode($condition), ENT_QUOTES).'"><p>Hidden text</p></div>';
    }

    /**
     * @param  array<array-key, mixed>  $condition
     */
    private static function key(array $condition): string
    {
        return (string) ContentConditions::parse(self::section($condition))['sections'][0]['key'];
    }
}

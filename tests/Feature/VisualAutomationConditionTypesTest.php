<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Contact;
use App\Models\ContactMail;
use App\Models\Segment;
use App\Models\Sequence;
use App\Models\SequenceStep;
use App\Models\Tag;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Models\VisualAutomationContactStep;
use App\Services\VisualAutomationConditionEvaluator;
use App\Services\VisualAutomationEngine;
use App\Support\VisualAutomationSplit;
use Carbon\Carbon;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The engagement, attribute, segment and random split conditions of a
 * visual automation. Each test runs a workflow with a condition. The yes
 * branch adds one tag and the no branch adds another tag.
 */
class VisualAutomationConditionTypesTest extends TestCase
{
    use RefreshDatabase;

    private VisualAutomationEngine $engine;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->engine = app(VisualAutomationEngine::class);
        $this->user = User::factory()->create();
        $this->actingAsTenant($this->user->client_id);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $condition
     */
    private function automationWith(array $condition): VisualAutomation
    {
        $yes = Tag::factory()->for($this->user)->create(['name' => 'yes-'.uniqid()]);
        $no = Tag::factory()->for($this->user)->create(['name' => 'no-'.uniqid()]);
        $node = fn (string $id, string $type, array $data): array => ['id' => $id, 'type' => $type, 'position' => ['x' => 0, 'y' => 0], 'data' => $data];

        return VisualAutomation::factory()->for($this->user)->live()->create([
            'workflow' => [
                'nodes' => [
                    $node('trigger-1', 'trigger', ['trigger_type' => 'tag_added', 'value' => null]),
                    $node('cond-1', 'condition', $condition),
                    $node('yes-1', 'action', ['action_type' => 'add_tag', 'value' => $yes->id]),
                    $node('no-1', 'action', ['action_type' => 'add_tag', 'value' => $no->id]),
                ],
                'edges' => [
                    ['id' => 'e1', 'source' => 'trigger-1', 'target' => 'cond-1'],
                    ['id' => 'e2', 'source' => 'cond-1', 'target' => 'yes-1', 'sourceHandle' => 'yes'],
                    ['id' => 'e3', 'source' => 'cond-1', 'target' => 'no-1', 'sourceHandle' => 'no'],
                ],
            ],
        ]);
    }

    /**
     * Run the condition for the contact. Return "yes" or "no".
     *
     * @param  array<string, mixed>  $condition
     */
    private function branchFor(Contact $contact, array $condition): string
    {
        $automation = $this->automationWith($condition);
        $this->engine->enroll($automation, $contact);
        $this->engine->processAllPending();

        return $this->branchTaken($automation, $contact);
    }

    private function branchTaken(VisualAutomation $automation, Contact $contact): string
    {
        $steps = VisualAutomationContactStep::query()
            ->whereHas('enrollment', fn ($q) => $q->where('visual_automation_id', $automation->id)->where('contact_id', $contact->id))
            ->pluck('node_id')
            ->all();

        $this->assertContains('cond-1', $steps);
        $this->assertCount(2, $steps, 'The condition must start exactly one branch.');

        return in_array('yes-1', $steps, true) ? 'yes' : 'no';
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function contact(array $attributes = []): Contact
    {
        return Contact::factory()->for($this->user)->create($attributes);
    }

    private function sequenceStep(?User $user = null): SequenceStep
    {
        $sequence = Sequence::factory()->for($user ?? $this->user)->create();

        return SequenceStep::factory()->for($sequence)->create();
    }

    // Engagement: opened_email and clicked_email.

    public function test_opened_email_takes_yes_when_the_contact_opened_a_mail_in_the_window(): void
    {
        $contact = $this->contact();
        ContactMail::factory()->for($contact)->create(['opened_at' => now()->subDays(3)]);

        $this->assertSame('yes', $this->branchFor($contact, ['condition_type' => 'opened_email', 'days' => 7]));
    }

    public function test_opened_email_takes_no_when_the_open_is_older_than_the_window(): void
    {
        $contact = $this->contact();
        ContactMail::factory()->for($contact)->create(['opened_at' => now()->subDays(8)]);

        $this->assertSame('no', $this->branchFor($contact, ['condition_type' => 'opened_email', 'days' => 7]));
    }

    public function test_opened_email_takes_no_when_the_contact_never_opened_a_mail(): void
    {
        $contact = $this->contact();
        ContactMail::factory()->for($contact)->create(['opened_at' => null, 'clicked_at' => null]);

        $this->assertSame('no', $this->branchFor($contact, ['condition_type' => 'opened_email', 'days' => 30]));
    }

    public function test_the_window_includes_its_first_second_and_excludes_the_second_before(): void
    {
        Carbon::setTestNow('2026-06-15 12:00:00');
        $inside = $this->contact();
        $outside = $this->contact();
        ContactMail::factory()->for($inside)->create(['opened_at' => Carbon::parse('2026-06-08 12:00:00')]);
        ContactMail::factory()->for($outside)->create(['opened_at' => Carbon::parse('2026-06-08 11:59:59')]);

        $this->assertSame('yes', $this->branchFor($inside, ['condition_type' => 'opened_email', 'days' => 7]));
        $this->assertSame('no', $this->branchFor($outside, ['condition_type' => 'opened_email', 'days' => 7]));
    }

    public function test_the_window_accepts_1_and_365_days(): void
    {
        Carbon::setTestNow('2026-06-15 12:00:00');
        $recent = $this->contact();
        ContactMail::factory()->for($recent)->create(['opened_at' => now()->subHours(23)]);
        $old = $this->contact();
        ContactMail::factory()->for($old)->create(['opened_at' => now()->subDays(364)]);

        $this->assertSame('yes', $this->branchFor($recent, ['condition_type' => 'opened_email', 'days' => 1]));
        $this->assertSame('yes', $this->branchFor($old, ['condition_type' => 'opened_email', 'days' => 365]));
    }

    public function test_a_one_day_window_excludes_an_open_of_two_days_ago(): void
    {
        $contact = $this->contact();
        ContactMail::factory()->for($contact)->create(['opened_at' => now()->subDays(2)]);

        $this->assertSame('no', $this->branchFor($contact, ['condition_type' => 'opened_email', 'days' => 1]));
    }

    public function test_clicked_email_reads_the_click_and_not_the_open(): void
    {
        $clicker = $this->contact();
        $opener = $this->contact();
        ContactMail::factory()->for($clicker)->create(['opened_at' => now()->subDay(), 'clicked_at' => now()->subDay()]);
        ContactMail::factory()->for($opener)->create(['opened_at' => now()->subDay(), 'clicked_at' => null]);

        $this->assertSame('yes', $this->branchFor($clicker, ['condition_type' => 'clicked_email', 'days' => 7]));
        $this->assertSame('no', $this->branchFor($opener, ['condition_type' => 'clicked_email', 'days' => 7]));
    }

    public function test_an_engagement_condition_with_a_sequence_counts_only_the_mails_of_that_sequence(): void
    {
        $step = $this->sequenceStep();
        $otherStep = $this->sequenceStep();
        $inSequence = $this->contact();
        $otherSequence = $this->contact();
        $newsletterOnly = $this->contact();
        ContactMail::factory()->for($inSequence)->forSequenceStep($step)->create(['opened_at' => now()->subDay()]);
        ContactMail::factory()->for($otherSequence)->forSequenceStep($otherStep)->create(['opened_at' => now()->subDay()]);
        ContactMail::factory()->for($newsletterOnly)->create(['opened_at' => now()->subDay()]);

        $condition = ['condition_type' => 'opened_email', 'days' => 7, 'value' => $step->sequence_id];

        $this->assertSame('yes', $this->branchFor($inSequence, $condition));
        $this->assertSame('no', $this->branchFor($otherSequence, $condition));
        $this->assertSame('no', $this->branchFor($newsletterOnly, $condition));
    }

    public function test_a_sequence_of_another_client_does_not_count(): void
    {
        $stranger = User::factory()->create();
        $foreignStep = $this->sequenceStep($stranger);
        $contact = $this->contact();
        ContactMail::factory()->for($contact)->create([
            'mailable_type' => SequenceStep::class,
            'mailable_id' => $foreignStep->id,
            'opened_at' => now()->subDay(),
        ]);

        $this->assertSame('no', $this->branchFor($contact, ['condition_type' => 'opened_email', 'days' => 7, 'value' => $foreignStep->sequence_id]));
    }

    public function test_a_mail_row_of_another_client_does_not_count(): void
    {
        $contact = $this->contact();
        $otherClient = Client::factory()->create();
        ContactMail::factory()->for($contact)->create(['client_id' => $otherClient->id, 'opened_at' => now()->subDay()]);

        $this->assertSame('no', $this->branchFor($contact, ['condition_type' => 'opened_email', 'days' => 7]));
    }

    public function test_the_engagement_query_reads_only_the_mails_of_the_contact_and_the_client(): void
    {
        $contact = $this->contact();
        $automation = $this->automationWith(['condition_type' => 'clicked_email', 'days' => 7]);
        $this->engine->enroll($automation, $contact);
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            if (str_contains($query->sql, 'contact_mails')) {
                $queries[] = $query->sql;
            }
        });

        $this->engine->processAllPending();

        $this->assertCount(1, $queries);
        $this->assertMatchesRegularExpression('/["`]contact_id["`] = \?/', $queries[0]);
        $this->assertMatchesRegularExpression('/["`]client_id["`] = \?/', $queries[0]);
        $this->assertMatchesRegularExpression('/["`]clicked_at["`] >= \?/', $queries[0]);
    }

    public function test_an_engagement_condition_with_a_bad_window_takes_no(): void
    {
        $contact = $this->contact();
        ContactMail::factory()->for($contact)->create(['opened_at' => now()->subDay()]);

        $this->assertSame('no', $this->branchFor($contact, ['condition_type' => 'opened_email', 'days' => 0]));
        $this->assertSame('no', $this->branchFor($contact, ['condition_type' => 'opened_email', 'days' => 'abc']));
        $this->assertSame('no', $this->branchFor($contact, ['condition_type' => 'opened_email']));
    }

    // Attribute.

    public function test_attribute_takes_yes_and_no_by_the_value_of_the_contact(): void
    {
        $pro = $this->contact(['extra_attributes' => ['plan' => 'pro']]);
        $free = $this->contact(['extra_attributes' => ['plan' => 'free']]);
        $condition = ['condition_type' => 'attribute', 'attribute_key' => 'plan', 'operator' => 'equals', 'attribute_value' => 'pro'];

        $this->assertSame('yes', $this->branchFor($pro, $condition));
        $this->assertSame('no', $this->branchFor($free, $condition));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function missingAttributeAnswers(): array
    {
        return [
            'equals' => ['equals', 'pro', 'no'],
            'not_equals' => ['not_equals', 'pro', 'yes'],
            'contains' => ['contains', 'pro', 'no'],
            'is_set' => ['is_set', '', 'no'],
            'is_not_set' => ['is_not_set', '', 'yes'],
            'greater_than' => ['greater_than', '5', 'no'],
            'less_than' => ['less_than', '5', 'no'],
        ];
    }

    #[DataProvider('missingAttributeAnswers')]
    public function test_a_missing_attribute_gives_the_right_branch_for_each_operator(string $operator, string $value, string $branch): void
    {
        $contact = $this->contact(['extra_attributes' => ['other' => 'x']]);

        $this->assertSame($branch, $this->branchFor($contact, [
            'condition_type' => 'attribute', 'attribute_key' => 'plan', 'operator' => $operator, 'attribute_value' => $value,
        ]));
    }

    public function test_a_contact_with_no_attributes_at_all_counts_as_missing(): void
    {
        $contact = $this->contact(['extra_attributes' => null]);

        $this->assertSame('yes', $this->branchFor($contact, ['condition_type' => 'attribute', 'attribute_key' => 'plan', 'operator' => 'is_not_set']));
        $this->assertSame('no', $this->branchFor($contact, ['condition_type' => 'attribute', 'attribute_key' => 'plan', 'operator' => 'is_set']));
    }

    public function test_an_attribute_condition_with_an_unknown_operator_takes_no(): void
    {
        $contact = $this->contact(['extra_attributes' => ['plan' => 'pro']]);

        $this->assertSame('no', $this->branchFor($contact, ['condition_type' => 'attribute', 'attribute_key' => 'plan', 'operator' => 'near', 'attribute_value' => 'pro']));
    }

    // Segments.

    /**
     * @param  array<int, mixed>  $filters
     */
    private function segment(array $filters, ?int $clientId = null): Segment
    {
        return Segment::factory()->create(['client_id' => $clientId ?? $this->user->client_id, 'filters' => $filters]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function proFilter(): array
    {
        return [['category' => 'attributes', 'mode' => 'all', 'values' => [['key' => 'plan', 'operator' => 'equals', 'value' => 'pro']]]];
    }

    public function test_in_segment_and_not_in_segment_follow_the_segment_filters(): void
    {
        $segment = $this->segment(self::proFilter());
        $pro = $this->contact(['extra_attributes' => ['plan' => 'pro']]);
        $free = $this->contact(['extra_attributes' => ['plan' => 'free']]);

        $this->assertSame('yes', $this->branchFor($pro, ['condition_type' => 'in_segment', 'value' => $segment->id]));
        $this->assertSame('no', $this->branchFor($free, ['condition_type' => 'in_segment', 'value' => $segment->id]));
        $this->assertSame('no', $this->branchFor($pro, ['condition_type' => 'not_in_segment', 'value' => $segment->id]));
        $this->assertSame('yes', $this->branchFor($free, ['condition_type' => 'not_in_segment', 'value' => $segment->id]));
    }

    public function test_a_segment_with_a_tag_filter_reads_the_tags_of_the_contact(): void
    {
        $vip = Tag::factory()->for($this->user)->create(['name' => 'vip']);
        $segment = $this->segment([['category' => 'tags', 'mode' => 'any', 'values' => ['vip']]]);
        $tagged = $this->contact();
        $tagged->tags()->attach($vip);
        $untagged = $this->contact();

        $this->assertSame('yes', $this->branchFor($tagged, ['condition_type' => 'in_segment', 'value' => $segment->id]));
        $this->assertSame('yes', $this->branchFor($untagged, ['condition_type' => 'not_in_segment', 'value' => $segment->id]));
    }

    public function test_a_segment_with_no_filters_matches_each_contact(): void
    {
        $segment = $this->segment([]);
        $contact = $this->contact();

        $this->assertSame('yes', $this->branchFor($contact, ['condition_type' => 'in_segment', 'value' => $segment->id]));
        $this->assertSame('no', $this->branchFor($contact, ['condition_type' => 'not_in_segment', 'value' => $segment->id]));
    }

    public function test_an_archived_segment_still_works(): void
    {
        $segment = $this->segment(self::proFilter());
        $segment->update(['archived_at' => now()]);
        $pro = $this->contact(['extra_attributes' => ['plan' => 'pro']]);

        $this->assertSame('yes', $this->branchFor($pro, ['condition_type' => 'in_segment', 'value' => $segment->id]));
    }

    /**
     * @return array<string, array{0: array<int, mixed>}>
     */
    public static function unreadableFilters(): array
    {
        return [
            'an entry that is not a filter' => [['junk']],
            'unknown category' => [[['category' => 'shoe_size', 'mode' => 'all', 'values' => ['42']]]],
            'unknown mode' => [[['category' => 'tags', 'mode' => 'most', 'values' => ['vip']]]],
            'unknown attribute operator' => [[['category' => 'attributes', 'mode' => 'all', 'values' => [['key' => 'plan', 'operator' => 'near', 'value' => 'x']]]]],
            'unknown engagement window' => [[['category' => 'engagement', 'operator' => 'opened', 'values' => ['within' => 'someday']]]],
            'second filter unreadable after an or' => [[
                ['category' => 'attributes', 'mode' => 'all', 'values' => [['key' => 'plan', 'operator' => 'equals', 'value' => 'free']]],
                ['connector' => 'or', 'category' => 'shoe_size', 'mode' => 'all', 'values' => ['42']],
            ]],
            'none of a deleted tag' => [[['category' => 'tags', 'mode' => 'none', 'values' => ['deleted-tag']]]],
            'none of a deleted list' => [[['category' => 'lists', 'mode' => 'none', 'values' => [999999]]]],
            'none of a deleted topic' => [[['category' => 'topics', 'mode' => 'none', 'values' => [999999]]]],
        ];
    }

    /**
     * @param  array<int, mixed>  $filters
     */
    #[DataProvider('unreadableFilters')]
    public function test_a_segment_that_cannot_be_read_fails_closed_on_both_conditions(array $filters): void
    {
        $segment = $this->segment($filters);
        $contact = $this->contact(['extra_attributes' => ['plan' => 'pro']]);

        $this->assertSame('no', $this->branchFor($contact, ['condition_type' => 'in_segment', 'value' => $segment->id]));
        $this->assertSame('no', $this->branchFor($contact, ['condition_type' => 'not_in_segment', 'value' => $segment->id]));
    }

    public function test_a_segment_whose_filters_are_not_a_list_fails_closed_on_both_conditions(): void
    {
        $segment = $this->segment([]);
        DB::table('segments')->where('id', $segment->id)->update(['filters' => '"junk"']);
        $contact = $this->contact();

        $this->assertSame('no', $this->branchFor($contact, ['condition_type' => 'in_segment', 'value' => $segment->id]));
        $this->assertSame('no', $this->branchFor($contact, ['condition_type' => 'not_in_segment', 'value' => $segment->id]));
    }

    public function test_a_deleted_segment_fails_closed_on_both_conditions(): void
    {
        $segment = $this->segment(self::proFilter());
        $segmentId = $segment->id;
        $segment->delete();
        $contact = $this->contact();

        $this->assertSame('no', $this->branchFor($contact, ['condition_type' => 'in_segment', 'value' => $segmentId]));
        $this->assertSame('no', $this->branchFor($contact, ['condition_type' => 'not_in_segment', 'value' => $segmentId]));
    }

    public function test_a_segment_of_another_client_fails_closed_on_both_conditions(): void
    {
        $stranger = User::factory()->create();
        $segment = $this->segment([], $stranger->client_id);
        $contact = $this->contact();

        $this->assertSame('no', $this->branchFor($contact, ['condition_type' => 'in_segment', 'value' => $segment->id]));
        $this->assertSame('no', $this->branchFor($contact, ['condition_type' => 'not_in_segment', 'value' => $segment->id]));
    }

    // Random split.

    public function test_random_split_follows_the_bucket_of_the_enrollment_and_the_node(): void
    {
        foreach ([1, 50, 99] as $percent) {
            for ($i = 0; $i < 10; $i++) {
                $contact = $this->contact();
                $automation = $this->automationWith(['condition_type' => 'random_split', 'percent' => $percent]);
                $enrollment = $this->engine->enroll($automation, $contact);
                $this->engine->processAllPending();

                $expected = VisualAutomationSplit::bucket($enrollment->id, 'cond-1') < $percent ? 'yes' : 'no';
                $this->assertSame($expected, $this->branchTaken($automation, $contact));
            }
        }
    }

    public function test_random_split_gives_the_same_answer_each_time(): void
    {
        $evaluator = app(VisualAutomationConditionEvaluator::class);
        $automation = $this->automationWith(['condition_type' => 'random_split', 'percent' => 50]);
        $data = ['condition_type' => 'random_split', 'percent' => 50];

        foreach (range(1, 20) as $ignored) {
            $contact = $this->contact();
            $enrollment = $this->engine->enroll($automation, $contact);

            $first = $evaluator->evaluate('random_split', $contact, $data, $enrollment, 'cond-1');
            $again = $evaluator->evaluate('random_split', $contact, $data, $enrollment->fresh(), 'cond-1');

            $this->assertSame($first, $again);
        }
    }

    public function test_a_random_split_step_that_runs_again_takes_the_same_branch(): void
    {
        $contact = $this->contact();
        $automation = $this->automationWith(['condition_type' => 'random_split', 'percent' => 50]);
        $enrollment = $this->engine->enroll($automation, $contact);
        $expected = VisualAutomationSplit::bucket($enrollment->id, 'cond-1') < 50 ? 'yes' : 'no';

        $this->engine->processAllPending();
        $enrollment->steps()->where('node_id', '!=', 'cond-1')->delete();
        $enrollment->steps()->update(['status' => VisualAutomationContactStep::STATUS_PENDING]);
        $enrollment->refresh()->update(['status' => 'active', 'completed_at' => null]);
        $this->engine->processAllPending();

        $this->assertSame($expected, $this->branchTaken($automation, $contact));
    }

    public function test_random_split_with_a_bad_percent_takes_no(): void
    {
        foreach ([0, 100, 'abc', null] as $percent) {
            $this->assertSame('no', $this->branchFor($this->contact(), ['condition_type' => 'random_split', 'percent' => $percent]));
        }
    }
}

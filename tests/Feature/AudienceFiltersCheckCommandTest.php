<?php

namespace Tests\Feature;

use App\Enums\NewsletterStatus;
use App\Models\MailList;
use App\Models\Newsletter;
use App\Models\Segment;
use App\Models\Sequence;
use App\Models\SequenceStep;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\MakesOrphanRows;
use Tests\TestCase;

class AudienceFiltersCheckCommandTest extends TestCase
{
    use MakesOrphanRows;
    use RefreshDatabase;

    private const MISSING_SEGMENT_ID = 999999;

    public function test_it_lists_each_stored_audience_that_reaches_no_contact_and_changes_nothing(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $valid = [['connector' => 'and', 'category' => 'tags', 'mode' => 'any', 'values' => ['vip']]];

        $emptySegment = Segment::factory()->withFilters([
            ['connector' => 'and', 'category' => 'tags', 'mode' => 'any', 'values' => []],
        ])->create(['client_id' => $userA->client_id]);
        $brokenDate = Sequence::factory()->for($userB)->withFilters([
            ['connector' => 'and', 'category' => 'date', 'operator' => 'after', 'values' => ['date' => '2026-13-45']],
        ])->create();
        $unusableStep = SequenceStep::factory()->for($brokenDate)->create([
            'filters' => [...$valid, ['connector' => 'and', 'category' => 'lists', 'mode' => 'all', 'values' => ['abc']]],
        ]);
        $foreignSegment = Newsletter::factory()->for($userA)->create([
            'filters' => [],
            'segment_id' => Segment::factory()->create(['client_id' => $userB->client_id])->id,
        ]);
        $missingSegment = Newsletter::factory()->for($userB)->scheduled()->create(['filters' => []]);
        $this->makeOrphan('newsletters', $missingSegment->id, self::MISSING_SEGMENT_ID, 'segment_id');

        Newsletter::factory()->for($userA)->create(['filters' => $valid]);
        Newsletter::factory()->for($userA)->create(['filters' => [], 'segment_id' => null]);
        Newsletter::factory()->for($userA)->create([
            'status' => NewsletterStatus::Sent,
            'filters' => [['connector' => 'and', 'category' => 'tags', 'mode' => 'any', 'values' => []]],
        ]);
        $validSegment = Segment::factory()->withFilters($valid)->create(['client_id' => $userA->client_id]);
        Newsletter::factory()->for($userA)->create(['filters' => [], 'segment_id' => $validSegment->id]);

        $tables = ['segments', 'sequences', 'sequence_steps', 'newsletters'];
        $before = $this->rows($tables);
        $loads = [];
        Event::listen('eloquent.retrieved: *', function (string $event, array $models) use (&$loads): void {
            $loads[] = [$models[0], Tenant::id()];
        });

        $exitCode = Artisan::call('audience-filters:check');
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertSame($before, $this->rows($tables));
        $this->assertSame([
            "Client {$userA->client_id}, Segment {$emptySegment->id}: filter 1 (tags) cannot be read and reaches no contact. Open the record and fix the filter.",
            "Client {$userB->client_id}, Sequence {$brokenDate->id}: filter 1 (date) cannot be read and reaches no contact. Open the record and fix the filter.",
            "Client {$userB->client_id}, SequenceStep {$unusableStep->id}: filter 2 (lists) cannot be read and reaches no contact. Open the record and fix the filter.",
            "Client {$userA->client_id}, Newsletter {$foreignSegment->id}: the segment does not exist in this client, so the audience reaches no contact. Choose another segment.",
            "Client {$userB->client_id}, Newsletter {$missingSegment->id}: the segment does not exist in this client, so the audience reaches no contact. Choose another segment.",
        ], array_values(array_filter(explode("\n", $output))));

        $segmentLoads = array_filter($loads, fn (array $load): bool => $load[0] instanceof Segment && $load[1] !== null);
        $this->assertNotEmpty($segmentLoads, 'The segment of a newsletter or a sequence must load inside Tenant::run().');

        foreach ($segmentLoads as [$segment, $tenant]) {
            $this->assertSame($segment->client_id, $tenant, 'A segment loaded outside its own tenant.');
        }
    }

    /**
     * Mode none with one unusable value reaches no contact, so the check
     * lists it. Mode any keeps its usable values, so the check does not.
     */
    public function test_it_lists_mode_none_with_an_unusable_value_and_not_mode_any_with_a_usable_value(): void
    {
        $user = User::factory()->create();
        $list = MailList::factory()->for($user)->create();

        $noneWithUnusable = Newsletter::factory()->for($user)->create([
            'filters' => [['connector' => 'and', 'category' => 'lists', 'mode' => 'none', 'values' => ['abc']]],
        ]);
        Newsletter::factory()->for($user)->create([
            'filters' => [['connector' => 'and', 'category' => 'lists', 'mode' => 'any', 'values' => [$list->id, 'abc']]],
        ]);

        Artisan::call('audience-filters:check');

        $this->assertSame([
            "Client {$user->client_id}, Newsletter {$noneWithUnusable->id}: filter 1 (lists) cannot be read and reaches no contact. Open the record and fix the filter.",
        ], array_values(array_filter(explode("\n", Artisan::output()))));
    }

    public function test_it_says_that_no_action_is_needed_when_each_stored_audience_can_be_read(): void
    {
        $user = User::factory()->create();
        Newsletter::factory()->for($user)->create(['filters' => []]);

        $this->artisan('audience-filters:check')
            ->expectsOutput('Each stored audience filter can be read: no action.')
            ->assertSuccessful();
    }

    /**
     * @param  list<string>  $tables
     * @return array<string, list<array<string, mixed>>>
     */
    private function rows(array $tables): array
    {
        return collect($tables)->mapWithKeys(fn (string $table): array => [
            $table => DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
        ])->all();
    }
}

<?php

namespace Tests\Feature;

use App\Mcp\Servers\ByoMailerServer;
use App\Mcp\Tools\ListListsTool;
use App\Mcp\Tools\ListSequencesTool;
use App\Mcp\Tools\ListTagsTool;
use App\Models\Contact;
use App\Models\MailList;
use App\Models\Sequence;
use App\Models\Tag;
use App\Models\Topic;
use App\Models\User;
use App\Services\SequenceStatusService;
use App\Support\Tenant;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The contact counts of tags, lists, topics and sequences read only the pivot
 * table. These tests make sure that the numbers are the same as a count
 * through `contacts`, and that no count joins `contacts`.
 */
class ContactCountsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private User $otherUser;

    private Tag $tag;

    private MailList $list;

    private Topic $topic;

    private Sequence $sequence;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        [$this->tag, $this->list, $this->topic, $this->sequence] = $this->audiencesWithThreeContacts($this->user);

        // Another client has the same kinds of records with its own contacts.
        $this->otherUser = User::factory()->create();
        $this->audiencesWithThreeContacts($this->otherUser);
    }

    /**
     * The count reads the pivot rows of one record. Without this index, it
     * reads the pivot rows of all clients.
     */
    public function test_the_pivot_tables_have_an_index_on_the_counted_record(): void
    {
        $this->assertTrue(Schema::hasIndex('contact_tag', ['tag_id']));
        $this->assertTrue(Schema::hasIndex('contact_list', ['list_id']));
        $this->assertTrue(Schema::hasIndex('contact_sequence', ['sequence_id']));
        $this->assertTrue(Schema::hasIndex('contact_topic', ['topic_id', 'unsubscribed_at']));
    }

    public function test_the_count_is_the_same_as_a_count_through_the_contacts(): void
    {
        Tenant::run($this->user->client_id, function (): void {
            foreach ([$this->tag, $this->list, $this->topic, $this->sequence] as $model) {
                $counted = $model->newQuery()->withPivotContactsCount()->findOrFail($model->getKey());

                $this->assertSame(3, $counted->contacts_count);
                $this->assertSame($model->contacts()->count(), $counted->contacts_count);
                $this->assertSame(3, $model->pivotContactsCount());
            }
        });
    }

    public function test_the_count_keeps_the_pivot_conditions_and_the_columns_of_the_parent(): void
    {
        Tenant::run($this->user->client_id, function (): void {
            $sequence = Sequence::query()->withContactCounts()->findOrFail($this->sequence->id);

            $this->assertSame($this->sequence->name, $sequence->name);
            $this->assertSame(3, $sequence->contacts_count);
            $this->assertSame(1, $sequence->completed_count);
            $this->assertSame(1, $this->sequence->pivotContactsCount(fn ($pivot) => $pivot->whereNotNull('completed_at')));
        });
    }

    /**
     * @param  Closure(Contact): mixed  $delete
     */
    #[DataProvider('waysToDeleteAContact')]
    public function test_a_deleted_contact_leaves_the_counts(Closure $delete): void
    {
        Tenant::run($this->user->client_id, function () use ($delete): void {
            $delete($this->tag->contacts()->firstOrFail());

            foreach ([$this->tag, $this->list, $this->topic, $this->sequence] as $model) {
                $this->assertSame(2, $model->pivotContactsCount());
                $this->assertSame($model->contacts()->count(), $model->pivotContactsCount());
            }
        });
    }

    /**
     * @return array<string, array{Closure(Contact): mixed}>
     */
    public static function waysToDeleteAContact(): array
    {
        return [
            'through the model' => [fn (Contact $contact) => $contact->delete()],
            'through the query builder' => [fn (Contact $contact) => DB::table('contacts')->where('id', $contact->id)->delete()],
        ];
    }

    /**
     * The count trusts the pivot rows. So a contact must never join a record
     * of another client.
     */
    public function test_a_contact_cannot_join_the_records_of_another_client(): void
    {
        $contact = Tenant::run($this->otherUser->client_id, fn (): Contact => Contact::factory()->for($this->otherUser)->create());

        $this->actingAs($this->otherUser);
        $this->post(route('contacts.tags.sync', $contact), ['tag_ids' => [$this->tag->id]]);
        $this->post(route('contacts.lists.sync', $contact), ['list_ids' => [$this->list->id]]);
        $this->post(route('contacts.sequences.enroll'), ['sequence_id' => $this->sequence->id, 'contact_ids' => [$contact->id]]);

        foreach ([$this->tag, $this->list, $this->topic, $this->sequence] as $model) {
            $this->assertSame(3, $model->pivotContactsCount());
        }
    }

    public function test_the_pages_count_the_contacts_of_the_client_without_a_join_on_contacts(): void
    {
        $this->actingAs($this->user);

        $this->assertNoCountJoinsContacts(function (): void {
            $this->get(route('tags.index'))->assertInertia(fn (Assert $page) => $page
                ->has('tags', 1)
                ->where('tags.0.contacts_count', 3));

            $this->get(route('lists.index'))->assertInertia(fn (Assert $page) => $page
                ->has('lists', 1)
                ->where('lists.0.contacts_count', 3));

            $this->get(route('lists.show', $this->list))->assertInertia(fn (Assert $page) => $page
                ->where('list.contacts_count', 3)
                ->has('topics', 1)
                ->where('topics.0.subscribed_count', 2));

            $this->get(route('sequences.index'))->assertInertia(fn (Assert $page) => $page
                ->has('sequences', 1)
                ->where('sequences.0.contacts_count', 3)
                ->where('sequences.0.completed_count', 1)
                ->where('sequences.0.active_count', 2));

            $this->get(route('sequences.show', $this->sequence))->assertInertia(fn (Assert $page) => $page
                ->where('sequence.contacts_count', 3));

            $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
                ->loadDeferredProps('secondary', fn (Assert $page) => $page
                    ->has('recentSequences', 1)
                    ->where('recentSequences.0.active_count', 2)
                    ->where('recentSequences.0.completed_count', 1)));
        });
    }

    public function test_the_api_counts_the_contacts_of_the_client_without_a_join_on_contacts(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        $this->assertNoCountJoinsContacts(function (): void {
            $this->getJson('/api/v1/sequences')
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.contacts_count', 3);

            $this->getJson("/api/v1/sequences/{$this->sequence->id}/stats")
                ->assertOk()
                ->assertJsonPath('data.stats.contacts', 3);
        });
    }

    public function test_the_mcp_tools_count_the_contacts_of_the_client_without_a_join_on_contacts(): void
    {
        $this->assertNoCountJoinsContacts(function (): void {
            ByoMailerServer::actingAs($this->user)->tool(ListTagsTool::class, [])
                ->assertStructuredContent(fn ($json) => $json->where('count', 1)->where('tags.0.contacts_count', 3)->etc());

            ByoMailerServer::actingAs($this->user)->tool(ListListsTool::class, [])
                ->assertStructuredContent(fn ($json) => $json
                    ->where('count', 1)
                    ->where('lists.0.contacts_count', 3)
                    ->where('lists.0.topics.0.subscribed_count', 2)
                    ->etc());

            ByoMailerServer::actingAs($this->user)->tool(ListSequencesTool::class, [])
                ->assertStructuredContent(fn ($json) => $json->where('count', 1)->where('sequences.0.contacts_count', 3)->etc());
        });
    }

    public function test_the_status_impact_counts_only_the_contacts_that_did_not_finish(): void
    {
        Tenant::run($this->user->client_id, function (): void {
            $this->assertNoCountJoinsContacts(function (): void {
                $impact = app(SequenceStatusService::class)->sequenceImpact($this->sequence);

                $this->assertSame(2, $impact['enrolled_contacts']);
            });
        });
    }

    /**
     * @return array{Tag, MailList, Topic, Sequence}
     */
    private function audiencesWithThreeContacts(User $user): array
    {
        return Tenant::run($user->client_id, function () use ($user): array {
            $contacts = Contact::factory()->for($user)->count(3)->create();
            $list = MailList::factory()->for($user)->create();
            /** @var array{Tag, MailList, Topic, Sequence} $audiences */
            $audiences = [
                Tag::factory()->for($user)->create(),
                $list,
                Topic::factory()->for($user)->create(['list_id' => $list->id]),
                Sequence::factory()->for($user)->create(['status' => 'live']),
            ];

            collect($audiences)->each(fn (Model $audience) => $audience->contacts()->attach($contacts->modelKeys()));

            $audiences[2]->contacts()->updateExistingPivot($contacts[0]->id, ['unsubscribed_at' => now()]);
            $audiences[3]->contacts()->updateExistingPivot($contacts[0]->id, ['completed_at' => now()]);

            return $audiences;
        });
    }

    private function assertNoCountJoinsContacts(Closure $callback): void
    {
        $queries = [];

        DB::listen(function ($query) use (&$queries): void {
            if (preg_match('/count\(\*\).*join\s+["`]contacts["`]|count\(\*\)[^()]*from\s+["`]contacts["`] inner join/is', $query->sql)) {
                $queries[] = $query->sql;
            }
        });

        $callback();

        $this->assertSame([], $queries);
    }
}

<?php

namespace Tests\Feature;

use App\Http\Controllers\ConditionOptionsController;
use App\Models\Contact;
use App\Models\ContactAttribute;
use App\Models\MailList;
use App\Models\Segment;
use App\Models\Tag;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ConditionOptionsControllerTest extends TestCase
{
    use RefreshDatabase;

    private const NOT_TRUNCATED = [
        'tags' => false,
        'lists' => false,
        'topics' => false,
        'attribute_keys' => false,
        'segments' => false,
    ];

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('condition-options'))->assertRedirect(route('login'));
    }

    public function test_it_returns_the_picker_options_of_the_client(): void
    {
        $user = User::factory()->create();
        $list = MailList::factory()->for($user)->create(['name' => 'Customers']);
        $topic = Topic::factory()->for($user)->create(['list_id' => $list->id, 'name' => 'Offers']);
        Tag::factory()->for($user)->create(['name' => 'vip']);
        ContactAttribute::factory()->for($user)->create(['name' => 'plan']);
        $segment = Segment::factory()->create(['client_id' => $user->client_id, 'name' => 'Old buyers', 'archived_at' => now()]);

        $this->actingAs($user)
            ->getJson(route('condition-options'))
            ->assertOk()
            ->assertExactJson([
                'tags' => [['name' => 'vip']],
                'lists' => [['id' => $list->id, 'name' => 'Customers']],
                'topics' => [['id' => $topic->id, 'name' => 'Offers', 'list_name' => 'Customers']],
                'attribute_keys' => ['plan'],
                'segments' => [['id' => $segment->id, 'name' => 'Old buyers', 'archived' => true]],
                'truncated' => self::NOT_TRUNCATED,
            ]);
    }

    public function test_a_user_of_another_client_never_sees_the_names(): void
    {
        $owner = User::factory()->create();
        $list = MailList::factory()->for($owner)->create(['name' => 'Secret list']);
        Topic::factory()->for($owner)->create(['list_id' => $list->id, 'name' => 'Secret topic']);
        Tag::factory()->for($owner)->create(['name' => 'secret-tag']);
        ContactAttribute::factory()->for($owner)->create(['name' => 'secret_key']);
        Segment::factory()->create(['client_id' => $owner->client_id, 'name' => 'Secret segment']);

        $response = $this->actingAs(User::factory()->create())
            ->getJson(route('condition-options'))
            ->assertOk()
            ->assertExactJson([
                'tags' => [],
                'lists' => [],
                'topics' => [],
                'attribute_keys' => [],
                'segments' => [],
                'truncated' => self::NOT_TRUNCATED,
            ]);

        $this->assertStringNotContainsStringIgnoringCase('secret', (string) $response->getContent());
    }

    public function test_a_teammate_sees_the_same_options(): void
    {
        $owner = User::factory()->create();
        MailList::factory()->for($owner)->create(['name' => 'Shared list']);
        Tag::factory()->for($owner)->create(['name' => 'shared-tag']);

        $this->actingAs(User::factory()->teammateOf($owner)->create())
            ->getJson(route('condition-options'))
            ->assertOk()
            ->assertJsonPath('lists.0.name', 'Shared list')
            ->assertJsonPath('tags.0.name', 'shared-tag');
    }

    public function test_the_json_has_no_contact_data(): void
    {
        $user = User::factory()->create();
        $tag = Tag::factory()->for($user)->create(['name' => 'vip']);
        ContactAttribute::factory()->for($user)->create(['name' => 'plan']);
        $contact = Contact::factory()->for($user)->create([
            'email' => 'private.person@example.com',
            'extra_attributes' => ['plan' => 'private-plan-value'],
        ]);
        $contact->tags()->attach($tag);

        $response = $this->actingAs($user)->getJson(route('condition-options'))->assertOk();

        $this->assertStringNotContainsString('private', (string) $response->getContent());
        $response->assertExactJson([
            'tags' => [['name' => 'vip']],
            'lists' => [],
            'topics' => [],
            'attribute_keys' => ['plan'],
            'segments' => [],
            'truncated' => self::NOT_TRUNCATED,
        ]);
    }

    public function test_attribute_keys_are_capped(): void
    {
        $user = User::factory()->create();
        DB::table('contact_attributes')->insert(array_map(fn (int $index): array => [
            'client_id' => $user->client_id,
            'user_id' => $user->id,
            'uuid' => (string) Str::uuid(),
            'name' => sprintf('key_%03d', $index),
        ], range(0, 500)));

        $this->actingAs($user)
            ->getJson(route('condition-options'))
            ->assertOk()
            ->assertJsonCount(500, 'attribute_keys')
            ->assertJsonPath('attribute_keys.0', 'key_000')
            ->assertJsonPath('truncated.attribute_keys', true)
            ->assertJsonPath('truncated.tags', false);
    }

    public function test_tags_are_capped_and_marked_as_truncated(): void
    {
        $user = User::factory()->create();
        DB::table('tags')->insert(array_map(fn (int $index): array => [
            'client_id' => $user->client_id,
            'user_id' => $user->id,
            'uuid' => (string) Str::uuid(),
            'name' => sprintf('tag_%04d', $index),
        ], range(0, ConditionOptionsController::MAX_OPTIONS)));

        $this->actingAs($user)
            ->getJson(route('condition-options'))
            ->assertOk()
            ->assertJsonCount(2000, 'tags')
            ->assertJsonPath('tags.0.name', 'tag_0000')
            ->assertJsonPath('tags.1999.name', 'tag_1999')
            ->assertJsonPath('truncated.tags', true)
            ->assertJsonPath('truncated.lists', false);
    }

    public function test_a_shared_cache_does_not_store_the_response(): void
    {
        $response = $this->actingAs(User::factory()->create())
            ->getJson(route('condition-options'))
            ->assertOk();

        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
    }

    public function test_the_throttle_refuses_requests_after_its_limit(): void
    {
        $user = User::factory()->create();

        for ($i = 0; $i < 30; $i++) {
            $this->actingAs($user)->getJson(route('condition-options'))->assertOk();
        }

        $this->actingAs($user)->getJson(route('condition-options'))->assertTooManyRequests();
    }
}

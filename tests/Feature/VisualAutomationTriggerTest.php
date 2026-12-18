<?php

namespace Tests\Feature;

use App\Events\ContactResubscribed;
use App\Events\ContactSubscribed;
use App\Models\Contact;
use App\Models\ContactAttribute;
use App\Models\MailList;
use App\Models\Tag;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Services\ContactMembership;
use App\Services\VisualAutomationEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The attribute, subscribe and resubscribe triggers, and workflows with
 * more than one trigger. Each trigger is an entry point. A contact starts
 * at the steps after the trigger that matched.
 */
class VisualAutomationTriggerTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Contact $contact;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->contact = Contact::factory()->for($this->user)->create();
        $this->actingAsTenant($this->user->client_id);
    }

    public function test_a_changed_attribute_enrolls_the_contact(): void
    {
        $automation = $this->liveAutomation([$this->trigger('t1', 'attribute_changed', ['attribute_key' => 'plan'])]);

        $this->contact->update(['extra_attributes' => ['plan' => 'pro']]);

        $this->assertEnrolledAt($automation, 'a-t1');
    }

    public function test_an_attribute_trigger_without_a_key_matches_each_attribute(): void
    {
        $automation = $this->liveAutomation([$this->trigger('t1', 'attribute_changed', ['attribute_key' => null])]);

        $this->contact->update(['extra_attributes' => ['city' => 'Lima']]);

        $this->assertEnrolledAt($automation, 'a-t1');
    }

    public function test_an_attribute_trigger_does_not_start_for_another_key(): void
    {
        $automation = $this->liveAutomation([$this->trigger('t1', 'attribute_changed', ['attribute_key' => 'plan'])]);

        $this->contact->update(['extra_attributes' => ['city' => 'Lima']]);

        $this->assertNotEnrolled($automation);
    }

    public function test_a_save_with_the_same_attribute_values_does_not_enroll_the_contact(): void
    {
        $this->contact->update(['extra_attributes' => ['plan' => 'pro']]);
        $automation = $this->liveAutomation([$this->trigger('t1', 'attribute_changed', ['attribute_key' => 'plan'])]);

        $this->contact->update(['extra_attributes' => ['plan' => 'pro'], 'name' => 'New name']);

        $this->assertNotEnrolled($automation);
    }

    public function test_a_new_subscriber_enrolls_the_contact(): void
    {
        $automation = $this->liveAutomation([$this->trigger('t1', 'contact_subscribed')]);
        $list = MailList::factory()->for($this->user)->create(['opt_in_enabled' => false]);

        app(ContactMembership::class)->attachToList($this->contact, $list);

        $this->assertEnrolledAt($automation, 'a-t1');
    }

    public function test_a_resubscribed_contact_enrolls(): void
    {
        $this->contact->update(['unsubscribed_at' => now()]);
        $automation = $this->liveAutomation([$this->trigger('t1', 'contact_resubscribed')]);

        $this->contact->update(['unsubscribed_at' => null]);

        $this->assertEnrolledAt($automation, 'a-t1');
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function eventsAndOtherTriggers(): array
    {
        return [
            'subscribe does not start a resubscribe trigger' => ['subscribed', 'contact_resubscribed'],
            'resubscribe does not start a subscribe trigger' => ['resubscribed', 'contact_subscribed'],
            'subscribe does not start an api trigger' => ['subscribed', 'api'],
            'subscribe does not start an attribute trigger' => ['subscribed', 'attribute_changed'],
        ];
    }

    #[DataProvider('eventsAndOtherTriggers')]
    public function test_an_event_does_not_start_another_trigger_type(string $event, string $triggerType): void
    {
        $automation = $this->liveAutomation([$this->trigger('t1', $triggerType)]);

        $this->dispatchContactEvent($event, $this->contact);

        $this->assertNotEnrolled($automation);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function contactEvents(): array
    {
        return [
            'subscribed' => ['subscribed', 'contact_subscribed'],
            'resubscribed' => ['resubscribed', 'contact_resubscribed'],
            'attribute changed' => ['attribute', 'attribute_changed'],
        ];
    }

    #[DataProvider('contactEvents')]
    public function test_a_draft_automation_does_not_enroll_the_contact(string $event, string $triggerType): void
    {
        $automation = $this->liveAutomation([$this->trigger('t1', $triggerType)]);
        $automation->update(['status' => VisualAutomation::STATUS_DRAFT]);

        $this->dispatchContactEvent($event, $this->contact);

        $this->assertNotEnrolled($automation);
    }

    #[DataProvider('contactEvents')]
    public function test_the_automation_of_another_client_does_not_enroll_the_contact(string $event, string $triggerType): void
    {
        $other = User::factory()->create();
        $automation = VisualAutomation::factory()->for($other)->live()->create([
            'workflow' => $this->workflow([$this->trigger('t1', $triggerType)]),
        ]);

        $this->dispatchContactEvent($event, $this->contact);

        $this->assertFalse(VisualAutomation::withoutGlobalScopes()->findOrFail($automation->id)
            ->enrollments()->withoutGlobalScopes()->exists());
    }

    public function test_a_contact_enters_through_the_trigger_that_matched(): void
    {
        $first = Tag::factory()->for($this->user)->create();
        $second = Tag::factory()->for($this->user)->create();
        $automation = $this->liveAutomation([
            $this->trigger('t1', 'tag_added', ['value' => $first->id]),
            $this->trigger('t2', 'tag_added', ['value' => $second->id]),
        ]);

        $this->contact->syncTags([$second->id], true);

        $this->assertEnrolledAt($automation, 'a-t2');
    }

    public function test_triggers_of_different_types_start_their_own_paths(): void
    {
        $tag = Tag::factory()->for($this->user)->create();
        $automation = $this->liveAutomation([
            $this->trigger('t1', 'tag_added', ['value' => $tag->id]),
            $this->trigger('t2', 'attribute_changed', ['attribute_key' => 'plan']),
        ]);

        $this->contact->update(['extra_attributes' => ['plan' => 'pro']]);

        $this->assertEnrolledAt($automation, 'a-t2');
    }

    public function test_two_matching_triggers_enroll_the_contact_one_time(): void
    {
        $tag = Tag::factory()->for($this->user)->create();
        $automation = $this->liveAutomation([
            $this->trigger('t1', 'tag_added', ['value' => null]),
            $this->trigger('t2', 'tag_added', ['value' => $tag->id]),
        ]);

        $this->contact->syncTags([$tag->id], true);

        $this->assertEnrolledAt($automation, 'a-t1');
    }

    public function test_an_enrolled_contact_does_not_enter_again_through_another_trigger(): void
    {
        $tag = Tag::factory()->for($this->user)->create();
        $automation = $this->liveAutomation([
            $this->trigger('t1', 'tag_added', ['value' => $tag->id]),
            $this->trigger('t2', 'attribute_changed', ['attribute_key' => null]),
        ]);

        $this->contact->syncTags([$tag->id], true);
        $this->contact->update(['extra_attributes' => ['plan' => 'pro']]);

        $this->assertEnrolledAt($automation, 'a-t1');
    }

    public function test_the_engine_starts_at_the_given_trigger(): void
    {
        $automation = $this->liveAutomation([
            $this->trigger('t1', 'api'),
            $this->trigger('t2', 'api'),
        ]);

        app(VisualAutomationEngine::class)->enroll($automation, $this->contact, $automation->findNode('t2'));

        $this->assertEnrolledAt($automation, 'a-t2');
    }

    public function test_the_engine_does_not_start_at_a_node_that_is_not_a_trigger(): void
    {
        $automation = $this->liveAutomation([$this->trigger('t1', 'api')]);

        $enrollment = app(VisualAutomationEngine::class)->enroll($automation, $this->contact, $automation->findNode('a-t1'));

        $this->assertNull($enrollment);
        $this->assertNotEnrolled($automation);
    }

    public function test_the_engine_starts_at_the_first_trigger_when_no_trigger_is_given(): void
    {
        $automation = $this->liveAutomation([
            $this->trigger('t1', 'api'),
            $this->trigger('t2', 'api'),
        ]);

        app(VisualAutomationEngine::class)->enroll($automation, $this->contact);

        $this->assertEnrolledAt($automation, 'a-t1');
    }

    public function test_matching_trigger_returns_the_first_trigger_that_matches(): void
    {
        $automation = VisualAutomation::factory()->for($this->user)->make([
            'workflow' => $this->workflow([
                $this->trigger('t1', 'tag_added', ['value' => 7]),
                $this->trigger('t2', 'attribute_changed', ['attribute_key' => 'plan']),
                $this->trigger('t3', 'api'),
            ]),
        ]);

        $this->assertSame('t1', $automation->matchingTrigger('tag_added', [7])['id']);
        $this->assertNull($automation->matchingTrigger('tag_added', [8]));
        $this->assertSame('t2', $automation->matchingTrigger('attribute_changed', ['plan', 'city'])['id']);
        $this->assertNull($automation->matchingTrigger('attribute_changed', ['city']));
        $this->assertSame('t3', $automation->matchingTrigger('api')['id']);
        $this->assertNull($automation->matchingTrigger('contact_subscribed'));
        $this->assertSame(['t1', 't2', 't3'], array_column($automation->triggerNodes(), 'id'));
    }

    public function test_the_builder_lists_the_attribute_keys_of_the_account_only(): void
    {
        ContactAttribute::factory()->create(['client_id' => $this->user->client_id, 'user_id' => $this->user->id, 'name' => 'plan']);
        $other = User::factory()->create();
        ContactAttribute::factory()->create(['client_id' => $other->client_id, 'user_id' => $other->id, 'name' => 'secret']);

        $this->actingAs($this->user)
            ->get(route('visual-automations.create'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('attributes', ['plan']));
    }

    private function dispatchContactEvent(string $event, Contact $contact): void
    {
        match ($event) {
            'subscribed' => ContactSubscribed::dispatch($contact),
            'resubscribed' => ContactResubscribed::dispatch($contact),
            'attribute' => $contact->update(['extra_attributes' => ['plan' => 'pro']]),
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function trigger(string $id, string $type, array $data = []): array
    {
        return [
            'id' => $id,
            'type' => 'trigger',
            'position' => ['x' => 0, 'y' => 0],
            'data' => ['trigger_type' => $type, 'value' => null, ...$data],
        ];
    }

    /**
     * Each trigger gets one action with the id "a-<trigger id>".
     *
     * @param  list<array<string, mixed>>  $triggers
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>}
     */
    private function workflow(array $triggers): array
    {
        $nodes = [];
        $edges = [];

        foreach ($triggers as $trigger) {
            $actionId = 'a-'.$trigger['id'];
            $nodes[] = $trigger;
            $nodes[] = [
                'id' => $actionId,
                'type' => 'action',
                'position' => ['x' => 0, 'y' => 100],
                'data' => ['action_type' => 'unsubscribe_contact', 'value' => null],
            ];
            $edges[] = ['id' => 'e-'.$trigger['id'], 'source' => $trigger['id'], 'target' => $actionId];
        }

        return ['nodes' => $nodes, 'edges' => $edges];
    }

    /**
     * @param  list<array<string, mixed>>  $triggers
     */
    private function liveAutomation(array $triggers): VisualAutomation
    {
        return VisualAutomation::factory()->for($this->user)->live()->create([
            'workflow' => $this->workflow($triggers),
        ]);
    }

    private function assertEnrolledAt(VisualAutomation $automation, string $nodeId): void
    {
        $enrollment = $automation->enrollments()->where('contact_id', $this->contact->id)->sole();

        $this->assertSame($nodeId, $enrollment->steps()->sole()->node_id);
    }

    private function assertNotEnrolled(VisualAutomation $automation): void
    {
        $this->assertFalse($automation->enrollments()->where('contact_id', $this->contact->id)->exists());
    }
}

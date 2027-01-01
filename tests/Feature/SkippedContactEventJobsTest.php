<?php

namespace Tests\Feature;

use App\Events\ContactAttributesChanged;
use App\Events\ContactClickedLink;
use App\Events\ContactListsSynced;
use App\Events\ContactResubscribed;
use App\Events\ContactSequenceFinished;
use App\Events\ContactSequencesSynced;
use App\Events\ContactSubscribed;
use App\Events\ContactTagsSynced;
use App\Listeners\AdvanceVisualAutomationOnSequenceFinished;
use App\Listeners\EnrollVisualAutomationsForChangedAttributes;
use App\Listeners\EnrollVisualAutomationsForClickedLink;
use App\Listeners\EnrollVisualAutomationsForFinishedSequence;
use App\Listeners\EnrollVisualAutomationsForResubscribedContact;
use App\Listeners\EnrollVisualAutomationsForSubscribedContact;
use App\Listeners\EnrollVisualAutomationsForSyncedLists;
use App\Listeners\EnrollVisualAutomationsForSyncedSequences;
use App\Listeners\EnrollVisualAutomationsForSyncedTags;
use App\Listeners\RunAutomationsForSyncedTags;
use App\Listeners\WebhookEventListener;
use App\Models\Automation;
use App\Models\Contact;
use App\Models\MailList;
use App\Models\Sequence;
use App\Models\Tag;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Models\VisualAutomationEnrollment;
use App\Models\WebhookEndpoint;
use App\Support\Tenant;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * An event queues a job only when the job has work. Many API clients send the
 * same tags and lists again on each update, so most of these jobs did nothing.
 */
class SkippedContactEventJobsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Contact $contact;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->contact = Contact::factory()->for($this->user)->create(['client_id' => $this->user->client_id]);
    }

    public function test_a_tag_sync_with_no_change_fires_no_event(): void
    {
        $this->liveAutomation('tag_added');
        [$kept, $added] = Tag::factory()->count(2)->for($this->user)->create()->modelKeys();
        $this->contact->tags()->attach($kept);
        Event::fake([ContactTagsSynced::class]);

        $this->asClient(function () use ($kept): void {
            $this->contact->syncTags([$kept]);
            $this->contact->syncTags([$kept], withoutDetaching: true);
            $this->contact->syncTags([], withoutDetaching: true);
        });

        Event::assertNotDispatched(ContactTagsSynced::class);

        $this->asClient(function () use ($kept, $added): void {
            $this->contact->syncTags([$kept, $added]);
            $this->contact->syncTags([$added]);
        });

        Event::assertDispatchedTimes(ContactTagsSynced::class, 2);
        Event::assertDispatched(ContactTagsSynced::class, fn (ContactTagsSynced $event): bool => $event->changes['attached'] === [$added]);
        Event::assertDispatched(ContactTagsSynced::class, fn (ContactTagsSynced $event): bool => array_values($event->changes['detached']) === [$kept]);
    }

    /**
     * A sync that writes only a pivot column, for example `opted_in_at`, gives
     * `updated` ids. No listener reads them.
     */
    public function test_a_list_sync_with_no_change_fires_no_event(): void
    {
        $this->liveAutomation('contact_added_to_list');
        [$kept, $added] = MailList::factory()->count(2)->for($this->user)->create()->modelKeys();
        $this->contact->lists()->attach($kept);
        Event::fake([ContactListsSynced::class]);

        $this->asClient(function () use ($kept): void {
            $this->contact->syncLists([$kept]);
            $this->contact->syncLists([$kept], withoutDetaching: true);

            $this->assertSame([$kept], $this->contact->syncLists([$kept => ['opted_in_at' => now()]])['updated']);
        });

        Event::assertNotDispatched(ContactListsSynced::class);

        $this->asClient(function () use ($kept, $added): void {
            $this->contact->syncLists([$kept, $added]);
            $this->contact->syncLists([$added]);
        });

        Event::assertDispatchedTimes(ContactListsSynced::class, 2);
    }

    /**
     * @return array<string, array{class-string, class-string}>
     */
    public static function enrollmentListeners(): array
    {
        return [
            'attributes changed' => [ContactAttributesChanged::class, EnrollVisualAutomationsForChangedAttributes::class],
            'link clicked' => [ContactClickedLink::class, EnrollVisualAutomationsForClickedLink::class],
            'sequence finished' => [ContactSequenceFinished::class, EnrollVisualAutomationsForFinishedSequence::class],
            'resubscribed' => [ContactResubscribed::class, EnrollVisualAutomationsForResubscribedContact::class],
            'subscribed' => [ContactSubscribed::class, EnrollVisualAutomationsForSubscribedContact::class],
            'lists synced' => [ContactListsSynced::class, EnrollVisualAutomationsForSyncedLists::class],
            'sequences synced' => [ContactSequencesSynced::class, EnrollVisualAutomationsForSyncedSequences::class],
            'tags synced' => [ContactTagsSynced::class, EnrollVisualAutomationsForSyncedTags::class],
        ];
    }

    #[DataProvider('enrollmentListeners')]
    public function test_an_enrollment_job_needs_a_live_visual_automation_of_the_client(string $event, string $listener): void
    {
        $automation = VisualAutomation::factory()->for($this->user)->create(['client_id' => $this->user->client_id]);
        VisualAutomation::factory()->live()->create();
        $payload = $this->event($event);
        Queue::fake();

        event($payload);

        $this->assertSame(0, $this->queuedJobs($listener), 'A draft or another client queued a job.');

        // The next event sees the activation at once, so no answer is in a cache.
        $automation->update(['status' => VisualAutomation::STATUS_LIVE]);
        event($payload);

        $this->assertSame(1, $this->queuedJobs($listener));
    }

    /**
     * The user activates the automation and the contact changes in one
     * transaction. The event waits for the commit, so it sees the activation.
     */
    public function test_an_activation_in_the_same_transaction_queues_the_enrollment_job(): void
    {
        $automation = VisualAutomation::factory()->for($this->user)->create(['client_id' => $this->user->client_id]);
        $tag = Tag::factory()->for($this->user)->create();
        Queue::fake();

        $this->asClient(fn () => DB::transaction(function () use ($automation, $tag): void {
            $automation->update(['status' => VisualAutomation::STATUS_LIVE]);
            $this->contact->syncTags([$tag->id]);
        }));

        $this->assertSame(1, $this->queuedJobs(EnrollVisualAutomationsForSyncedTags::class));
    }

    /**
     * The job of a paused automation makes the poll read the step again at
     * once after the next activation. A check of the live automations alone
     * loses that.
     */
    public function test_a_finished_sequence_needs_an_active_enrollment_to_advance(): void
    {
        $finished = $this->event(ContactSequenceFinished::class);
        $paused = VisualAutomation::factory()->for($this->user)->create(['client_id' => $this->user->client_id, 'status' => 'paused']);
        VisualAutomationEnrollment::factory()->completed()->create(['visual_automation_id' => $paused->id, 'contact_id' => $this->contact->id]);
        VisualAutomationEnrollment::factory()->create();
        Queue::fake();

        event($finished);

        $this->assertSame(0, $this->queuedJobs(AdvanceVisualAutomationOnSequenceFinished::class));

        VisualAutomationEnrollment::factory()->create(['visual_automation_id' => $paused->id, 'contact_id' => $this->contact->id]);
        event($finished);

        $this->assertSame(1, $this->queuedJobs(AdvanceVisualAutomationOnSequenceFinished::class));
    }

    public function test_a_webhook_job_needs_an_active_endpoint_of_the_client(): void
    {
        $endpoint = WebhookEndpoint::factory()->for($this->user)->inactive()->create(['client_id' => $this->user->client_id]);
        WebhookEndpoint::factory()->create();
        Queue::fake();

        event(new ContactSubscribed($this->contact));

        $this->assertSame(0, $this->queuedJobs(WebhookEventListener::class), 'An inactive endpoint or another client queued a job.');

        $endpoint->update(['active' => true]);
        event(new ContactSubscribed($this->contact));

        $this->assertSame(1, $this->queuedJobs(WebhookEventListener::class));
    }

    public function test_a_simple_automation_runs_with_no_visual_automation(): void
    {
        $this->liveAutomation('tag_added');
        $tag = Tag::factory()->for($this->user)->create();
        Queue::fake();

        $this->asClient(fn () => $this->contact->syncTags([$tag->id]));

        $this->assertSame(1, $this->queuedJobs(RunAutomationsForSyncedTags::class));
        $this->assertSame(0, $this->queuedJobs(EnrollVisualAutomationsForSyncedTags::class));
    }

    private function asClient(Closure $callback): void
    {
        Tenant::run($this->user->client_id, $callback);
    }

    private function liveAutomation(string $condition): Automation
    {
        return Automation::factory()->for($this->user)->create([
            'client_id' => $this->user->client_id,
            'condition' => ['type' => $condition, 'value' => 1],
        ]);
    }

    private function event(string $class): object
    {
        $changes = ['attached' => [1], 'detached' => [], 'updated' => []];

        return match ($class) {
            ContactAttributesChanged::class => new ContactAttributesChanged($this->contact, ['plan' => ['old' => null, 'new' => 'pro']]),
            ContactClickedLink::class => new ContactClickedLink($this->contact, 'offer'),
            ContactSequencesSynced::class => new ContactSequencesSynced($this->contact, $changes, new Collection),
            ContactSequenceFinished::class => new ContactSequenceFinished($this->contact, Sequence::factory()->for($this->user)->create(['client_id' => $this->user->client_id])),
            ContactListsSynced::class, ContactTagsSynced::class => new $class($this->contact, $changes),
            default => new $class($this->contact),
        };
    }

    private function queuedJobs(string $listener): int
    {
        return Queue::pushed(CallQueuedListener::class, fn (CallQueuedListener $job): bool => $job->class === $listener)->count();
    }
}

<?php

namespace Tests\Feature;

use App\Events\ContactListsSynced;
use App\Events\ContactTagsSynced;
use App\Http\Resources\Api\NewsletterResource;
use App\Listeners\EnforceSequenceFiltersOnListChange;
use App\Listeners\EnforceSequenceFiltersOnTagChange;
use App\Models\Contact;
use App\Models\ContactMail;
use App\Models\EmailCredential;
use App\Models\EmailIdentity;
use App\Models\Newsletter;
use App\Models\Segment;
use App\Models\Sequence;
use App\Models\SequenceStep;
use App\Models\Tag;
use App\Models\User;
use App\Services\NewsletterScheduleService;
use App\Services\NewsletterTransport;
use App\Services\SendNewsletterService;
use App\Services\SequenceStepScheduler;
use App\Support\Tenant;
use Illuminate\Bus\Batch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Carbon;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\Concerns\MakesOrphanRows;
use Tests\TestCase;

/**
 * A newsletter or a sequence that points to a segment that does not exist,
 * or to the segment of another client, cannot read its audience. It must
 * reach nobody, not every contact (B-036).
 */
class MissingSegmentAudienceTest extends TestCase
{
    use MakesOrphanRows;
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;

    private const MISSING_SEGMENT_ID = 999999;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-01-15 10:00:00'));
        $this->user = User::factory()->create();
        Contact::factory()->for($this->user)->count(2)->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_a_newsletter_with_a_missing_segment_does_not_send(): void
    {
        $newsletter = $this->queuedNewsletter();
        $this->makeOrphan('newsletters', $newsletter->id, self::MISSING_SEGMENT_ID, 'segment_id');

        $this->assertSendStops($newsletter);
    }

    public function test_a_newsletter_with_the_segment_of_another_client_does_not_send(): void
    {
        $newsletter = $this->queuedNewsletter();
        $newsletter->update(['segment_id' => $this->foreignSegment()->id]);

        $this->assertSendStops($newsletter);
    }

    public function test_a_newsletter_with_a_missing_segment_counts_no_recipient(): void
    {
        $newsletter = Newsletter::factory()->for($this->user)->create(['filters' => []]);
        $this->makeOrphan('newsletters', $newsletter->id, self::MISSING_SEGMENT_ID, 'segment_id');
        $this->actingAsTenant($this->user->client_id);

        $this->assertSame(0, app(NewsletterScheduleService::class)->recipientCount($this->user, $newsletter->fresh()));
    }

    public function test_the_api_still_shows_no_filter_for_a_missing_segment(): void
    {
        $newsletter = Newsletter::factory()->for($this->user)->create(['filters' => []]);
        $this->makeOrphan('newsletters', $newsletter->id, self::MISSING_SEGMENT_ID, 'segment_id');
        $this->actingAsTenant($this->user->client_id);

        $payload = NewsletterResource::make($newsletter->fresh())->resolve(Request::create('/'));

        $this->assertSame([], $payload['filters']);
    }

    public function test_a_newsletter_without_a_segment_or_filters_reaches_every_contact(): void
    {
        $newsletter = Newsletter::factory()->for($this->user)->create(['filters' => [], 'segment_id' => null]);
        $this->actingAsTenant($this->user->client_id);

        $this->assertSame(2, app(NewsletterScheduleService::class)->recipientCount($this->user, $newsletter));
    }

    public function test_an_archived_segment_keeps_its_filters(): void
    {
        $vip = Tag::factory()->for($this->user)->create(['name' => 'vip']);
        Contact::factory()->for($this->user)->create()->tags()->attach($vip);
        $segment = Segment::factory()->withFilters([
            ['connector' => 'and', 'category' => 'tags', 'mode' => 'any', 'values' => ['vip']],
        ])->create(['client_id' => $this->user->client_id, 'archived_at' => now()]);
        $newsletter = Newsletter::factory()->for($this->user)->create(['filters' => [], 'segment_id' => $segment->id]);
        $this->actingAsTenant($this->user->client_id);

        $this->assertSame(1, app(NewsletterScheduleService::class)->recipientCount($this->user, $newsletter));
    }

    public function test_the_sequence_cron_skips_a_contact_when_the_segment_is_missing(): void
    {
        [$sequence, $step] = $this->liveSequenceWithSegment();
        $contact = $this->enrolledContact($sequence);
        $this->makeOrphan('sequences', $sequence->id, self::MISSING_SEGMENT_ID, 'segment_id');

        $this->assertCronSkips($contact, $step);
    }

    public function test_the_sequence_cron_skips_a_contact_when_the_segment_belongs_to_another_client(): void
    {
        [$sequence, $step] = $this->liveSequenceWithSegment();
        $contact = $this->enrolledContact($sequence);
        $sequence->update(['segment_id' => $this->foreignSegment()->id]);

        $this->assertCronSkips($contact, $step);
    }

    public function test_the_next_step_is_not_scheduled_when_the_segment_is_missing(): void
    {
        [$sequence, $firstStep] = $this->liveSequenceWithSegment();
        $secondStep = SequenceStep::factory()->for($sequence)->create(['delay_days' => 2, 'delay_type' => 'days', 'status' => 'live']);
        $contact = $this->enrolledContact($sequence);
        $this->makeOrphan('sequences', $sequence->id, self::MISSING_SEGMENT_ID, 'segment_id');

        $mail = $this->mailFor($contact, $firstStep);
        Tenant::run($this->user->client_id, fn () => app(SequenceStepScheduler::class)->scheduleNextStep($mail));

        $this->assertNull($this->findMail($contact, $secondStep));
        $this->assertSequenceCompleted($contact, $sequence);
    }

    public function test_a_contact_does_not_join_a_sequence_whose_segment_is_missing(): void
    {
        [$sequence] = $this->liveSequenceWithSegment();
        $this->makeOrphan('sequences', $sequence->id, self::MISSING_SEGMENT_ID, 'segment_id');
        $contact = Contact::factory()->for($this->user)->create();

        Tenant::run($this->user->client_id, fn () => $contact->syncSequences([$sequence->id], true));

        $this->assertFalse($contact->sequences()->withoutGlobalScopes()->where('sequences.id', $sequence->id)->exists());
    }

    public function test_a_tag_change_exits_a_sequence_whose_segment_is_missing(): void
    {
        [$sequence] = $this->liveSequenceWithSegment();
        $contact = $this->enrolledContact($sequence);
        $this->makeOrphan('sequences', $sequence->id, self::MISSING_SEGMENT_ID, 'segment_id');

        Tenant::run($this->user->client_id, fn () => app(EnforceSequenceFiltersOnTagChange::class)->handle(new ContactTagsSynced($contact, [])));

        $this->assertSequenceCompleted($contact, $sequence);
    }

    public function test_a_list_change_exits_a_sequence_whose_segment_is_missing(): void
    {
        [$sequence] = $this->liveSequenceWithSegment();
        $contact = $this->enrolledContact($sequence);
        $this->makeOrphan('sequences', $sequence->id, self::MISSING_SEGMENT_ID, 'segment_id');

        Tenant::run($this->user->client_id, fn () => app(EnforceSequenceFiltersOnListChange::class)->handle(new ContactListsSynced($contact, [])));

        $this->assertSequenceCompleted($contact, $sequence);
    }

    private function queuedNewsletter(): Newsletter
    {
        $this->actingAsTenant($this->user->client_id);
        EmailCredential::factory()->for($this->user)->withTenant()->create();
        $identity = EmailIdentity::factory()->for($this->user)->create();
        $segment = Segment::factory()->withFilters([])->create(['client_id' => $this->user->client_id]);
        $newsletter = Newsletter::factory()->for($this->user)->create([
            'status' => 'queued',
            'filters' => [],
            'segment_id' => $segment->id,
        ]);
        $newsletter->message()->update([
            'email_identity_id' => $identity->id,
            'from_email' => $identity->email,
            'from_name' => 'Test Sender',
        ]);

        return $newsletter;
    }

    private function foreignSegment(): Segment
    {
        $otherUser = User::factory()->create();

        return Segment::factory()->withFilters([])->create(['client_id' => $otherUser->client_id]);
    }

    private function assertSendStops(Newsletter $newsletter): void
    {
        $transport = Mockery::mock(NewsletterTransport::class);
        $transport->shouldReceive('usesSesApi')->andReturn(true);
        $transport->shouldNotReceive('createTemplate');
        $transport->shouldReceive('getChunkSize')->andReturn(50);
        $this->app->instance(NewsletterTransport::class, $transport);

        $batch = Mockery::mock(Batch::class);
        $batch->shouldNotReceive('add');

        app(SendNewsletterService::class)->send($newsletter, $batch);

        $newsletter->refresh();
        $this->assertSame('failed', $newsletter->status->value);
        $this->assertSame(0, (int) $newsletter->total_contacts_reached);
    }

    /**
     * @return array{Sequence, SequenceStep}
     */
    private function liveSequenceWithSegment(): array
    {
        $this->withoutSesSendingLimit();
        EmailCredential::factory()->for($this->user)->create();
        $segment = Segment::factory()->withFilters([])->create(['client_id' => $this->user->client_id]);
        $sequence = Sequence::factory()->for($this->user)->create(['status' => 'live', 'filters' => [], 'segment_id' => $segment->id]);
        $step = SequenceStep::factory()->for($sequence)->create(['delay_days' => 0, 'delay_type' => 'days', 'status' => 'live']);

        return [$sequence, $step];
    }

    private function enrolledContact(Sequence $sequence): Contact
    {
        $contact = Contact::factory()->for($this->user)->create();
        Tenant::run($this->user->client_id, fn () => $contact->syncSequences([$sequence->id], true));

        return $contact;
    }

    private function assertCronSkips(Contact $contact, SequenceStep $step): void
    {
        $mailManager = Mockery::mock(MailManager::class);
        $mailManager->shouldNotReceive('build');
        $this->app->instance(MailManager::class, $mailManager);

        $this->artisan('contact-mails:send-due-sequence-steps')->assertExitCode(0);

        $mail = $this->mailFor($contact, $step);
        $this->assertSame('skipped', $mail->status);
        $this->assertSame(SequenceStepScheduler::FILTER_EXIT_REASON, $mail->failure_reason);
    }

    private function assertSequenceCompleted(Contact $contact, Sequence $sequence): void
    {
        $this->assertNotNull(
            $sequence->contacts()->withoutGlobalScopes()->whereKey($contact->id)->first()->pivot->completed_at
        );
    }

    private function mailFor(Contact $contact, SequenceStep $step): ContactMail
    {
        $mail = $this->findMail($contact, $step);
        $this->assertNotNull($mail);

        return $mail;
    }

    private function findMail(Contact $contact, SequenceStep $step): ?ContactMail
    {
        return ContactMail::withoutGlobalScopes()
            ->where('contact_id', $contact->id)
            ->where('mailable_type', SequenceStep::class)
            ->where('mailable_id', $step->id)
            ->first();
    }
}

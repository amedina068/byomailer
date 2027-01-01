<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Tag;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Models\VisualAutomationEnrollment;
use App\Services\VisualAutomationEngine;
use App\Support\VisualAutomationReentry;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The re-entry setting of a visual automation. A contact has at most one
 * active enrollment in an automation. The setting controls if the contact
 * can enter again after the earlier enrollment ended.
 */
class VisualAutomationReentryTest extends TestCase
{
    use RefreshDatabase;

    private VisualAutomationEngine $engine;

    private User $user;

    private Contact $contact;

    private Tag $tag;

    protected function setUp(): void
    {
        parent::setUp();

        $this->engine = app(VisualAutomationEngine::class);
        $this->user = User::factory()->create();
        $this->actingAsTenant($this->user->client_id);
        $this->contact = Contact::factory()->for($this->user)->create();
        $this->tag = Tag::factory()->for($this->user)->create();
    }

    public function test_a_new_automation_lets_a_contact_enter_only_one_time(): void
    {
        $automation = VisualAutomation::factory()->for($this->user)->create();

        $this->assertSame(VisualAutomationReentry::NEVER, $automation->refresh()->reentry);
        $this->assertNull($automation->reentry_wait_days);
    }

    public function test_never_blocks_a_second_entry_after_the_first_enrollment_ended(): void
    {
        $automation = $this->automation(VisualAutomationReentry::NEVER);

        $this->enrollAndFinish($automation);

        $this->assertNull($this->engine->enroll($automation, $this->contact));
        $this->assertSame(1, $automation->enrollments()->count());
    }

    /**
     * @return array<string, array{int|null}>
     */
    public static function noWait(): array
    {
        return [
            'zero days' => [0],
            'no wait value' => [null],
        ];
    }

    #[DataProvider('noWait')]
    public function test_after_exit_with_no_wait_lets_the_contact_enter_again_after_completion(?int $waitDays): void
    {
        $automation = $this->automation(VisualAutomationReentry::AFTER_EXIT, $waitDays);
        $first = $this->enrollAndFinish($automation);

        $second = $this->engine->enroll($automation, $this->contact);

        $this->assertNotNull($second);
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame('active', $second->status);
        $this->assertSame(2, $automation->enrollments()->count());
        $this->assertSame('completed', $first->refresh()->status);
    }

    public function test_the_wait_blocks_a_new_entry_until_the_days_pass(): void
    {
        $automation = $this->automation(VisualAutomationReentry::AFTER_EXIT, 7);
        $this->enrollAndFinish($automation);

        $this->travel(6)->days();
        $this->assertNull($this->engine->enroll($automation, $this->contact));

        $this->travel(1)->days();
        $this->assertNotNull($this->engine->enroll($automation, $this->contact));
        $this->assertSame(2, $automation->enrollments()->count());
    }

    public function test_the_wait_counts_from_the_newest_ended_enrollment(): void
    {
        $automation = $this->automation(VisualAutomationReentry::AFTER_EXIT, 3);
        $this->enrollAndFinish($automation);
        $this->travel(3)->days();
        $this->enrollAndFinish($automation);

        $this->travel(2)->days();
        $this->assertNull($this->engine->enroll($automation, $this->contact));

        $this->travel(1)->days();
        $this->assertNotNull($this->engine->enroll($automation, $this->contact));
    }

    public function test_an_active_enrollment_always_blocks_a_new_entry(): void
    {
        $automation = $this->automation(VisualAutomationReentry::AFTER_EXIT, 0, withDelay: true);
        $first = $this->engine->enroll($automation, $this->contact);
        $this->engine->processAllPending();

        $this->assertSame('active', $first->refresh()->status);
        $this->assertNull($this->engine->enroll($automation, $this->contact));
        $this->assertSame(1, $automation->enrollments()->count());
    }

    public function test_two_concurrent_enrolls_make_only_one_active_enrollment(): void
    {
        $automation = $this->automation(VisualAutomationReentry::AFTER_EXIT, 0);

        // Another worker enrolls the contact after this worker read the
        // earlier enrollments and before it writes its own enrollment.
        $injected = false;
        DB::listen(function (QueryExecuted $query) use (&$injected, $automation): void {
            if (! $injected && str_contains($query->sql, 'visual_automation_enrollments') && str_starts_with(strtolower($query->sql), 'select')) {
                $injected = true;
                VisualAutomationEnrollment::query()->create([
                    'visual_automation_id' => $automation->id,
                    'contact_id' => $this->contact->id,
                    'status' => 'active',
                    'enrolled_at' => now(),
                ]);
            }
        });

        $result = $this->engine->enroll($automation, $this->contact);

        $this->assertTrue($injected);
        $this->assertNull($result);
        $this->assertSame(1, $automation->enrollments()->where('status', 'active')->count());
        $this->assertSame(1, $automation->enrollments()->count());
    }

    public function test_the_database_refuses_a_second_active_enrollment(): void
    {
        $automation = $this->automation();
        VisualAutomationEnrollment::factory()->for($automation)->create(['contact_id' => $this->contact->id]);

        $this->expectException(UniqueConstraintViolationException::class);

        VisualAutomationEnrollment::factory()->for($automation)->create(['contact_id' => $this->contact->id]);
    }

    public function test_the_database_keeps_several_ended_enrollments_of_one_contact(): void
    {
        $automation = $this->automation();
        VisualAutomationEnrollment::factory()->for($automation)->completed()->count(2)->create(['contact_id' => $this->contact->id]);
        VisualAutomationEnrollment::factory()->for($automation)->create(['contact_id' => $this->contact->id]);

        $this->assertSame(3, $automation->enrollments()->count());
    }

    public function test_an_active_enrollment_holds_the_active_marker(): void
    {
        $automation = $this->automation(withDelay: true);

        $enrollment = $this->engine->enroll($automation, $this->contact);

        $this->assertSame($this->contact->id, (int) $enrollment->refresh()->active_contact_id);
    }

    public function test_completion_clears_the_active_marker(): void
    {
        $enrollment = $this->enrollAndFinish($this->automation());

        $this->assertSame('completed', $enrollment->status);
        $this->assertNull($enrollment->active_contact_id);
    }

    public function test_a_cancel_for_an_unsubscribed_contact_clears_the_active_marker(): void
    {
        $enrollment = $this->engine->enroll($this->automation(), $this->contact);
        $this->contact->update(['unsubscribed_at' => now()]);

        $this->engine->processAllPending();

        $enrollment->refresh();
        $this->assertSame('completed', $enrollment->status);
        $this->assertNull($enrollment->active_contact_id);
    }

    public function test_the_unsubscribe_action_clears_the_active_marker(): void
    {
        $enrollment = $this->engine->enroll($this->unsubscribeAutomation(), $this->contact);

        $this->engine->processAllPending();

        $enrollment->refresh();
        $this->assertSame('completed', $enrollment->status);
        $this->assertNull($enrollment->active_contact_id);
    }

    public function test_an_enrollment_with_no_first_step_clears_the_active_marker(): void
    {
        $automation = VisualAutomation::factory()->for($this->user)->live()->create([
            'workflow' => ['nodes' => [$this->node('trigger-1', 'trigger', ['trigger_type' => 'tag_added', 'value' => $this->tag->id])], 'edges' => []],
        ]);

        $enrollment = $this->engine->enroll($automation, $this->contact);

        $this->assertSame('completed', $enrollment->refresh()->status);
        $this->assertNull($enrollment->active_contact_id);
    }

    public function test_a_resubscribed_contact_can_enter_again_with_after_exit(): void
    {
        $automation = $this->unsubscribeAutomation(VisualAutomationReentry::AFTER_EXIT);
        $this->engine->enroll($automation, $this->contact);
        $this->engine->processAllPending();
        $this->assertNotNull($this->contact->refresh()->unsubscribed_at);

        $this->contact->update(['unsubscribed_at' => null]);

        $this->assertNotNull($this->engine->enroll($automation, $this->contact));
        $this->assertSame(2, $automation->enrollments()->count());
    }

    public function test_a_resubscribed_contact_cannot_enter_again_with_never(): void
    {
        $automation = $this->unsubscribeAutomation(VisualAutomationReentry::NEVER);
        $this->engine->enroll($automation, $this->contact);
        $this->engine->processAllPending();

        $this->contact->update(['unsubscribed_at' => null]);

        $this->assertNull($this->engine->enroll($automation, $this->contact));
    }

    public function test_each_enrollment_runs_its_own_steps(): void
    {
        $automation = $this->automation(VisualAutomationReentry::AFTER_EXIT, 0);
        $first = $this->enrollAndFinish($automation);

        $second = $this->engine->enroll($automation, $this->contact);
        $this->engine->processAllPending();

        $this->assertSame(['action-1'], $first->steps()->pluck('node_id')->all());
        $this->assertSame(['action-1'], $second->steps()->pluck('node_id')->all());
        $this->assertSame('completed', $second->steps()->sole()->status);
        $this->assertSame('completed', $second->refresh()->status);
    }

    public function test_a_tag_added_again_enrolls_the_contact_again(): void
    {
        $automation = $this->automation(VisualAutomationReentry::AFTER_EXIT, 0);

        $this->contact->syncTags([$this->tag->id], true);
        $this->engine->processAllPending();
        $this->contact->detachTags([$this->tag->id]);
        $this->contact->syncTags([$this->tag->id], true);

        $this->assertSame(2, $automation->enrollments()->where('contact_id', $this->contact->id)->count());
    }

    public function test_an_enrollment_in_another_automation_does_not_block_the_entry(): void
    {
        $this->enrollAndFinish($this->automation(VisualAutomationReentry::NEVER));
        $automation = $this->automation(VisualAutomationReentry::NEVER);

        $this->assertNotNull($this->engine->enroll($automation, $this->contact));
    }

    public function test_after_exit_does_not_enroll_a_contact_of_another_client(): void
    {
        $automation = $this->automation(VisualAutomationReentry::AFTER_EXIT, 0);
        $stranger = Contact::factory()->create();

        $this->assertNull($this->engine->enroll($automation, $stranger));
        $this->assertSame(0, $automation->enrollments()->count());
    }

    private function enrollAndFinish(VisualAutomation $automation): VisualAutomationEnrollment
    {
        $enrollment = $this->engine->enroll($automation, $this->contact);
        $this->assertNotNull($enrollment);
        $this->engine->processAllPending();

        return $enrollment->refresh();
    }

    private function automation(string $reentry = VisualAutomationReentry::NEVER, ?int $waitDays = null, bool $withDelay = false): VisualAutomation
    {
        $nodes = [
            $this->node('trigger-1', 'trigger', ['trigger_type' => 'tag_added', 'value' => $this->tag->id]),
            $this->node('action-1', 'action', ['action_type' => 'add_tag', 'value' => $this->tag->id]),
        ];
        $edges = [['id' => 'e1', 'source' => 'trigger-1', 'target' => 'action-1']];

        if ($withDelay) {
            $nodes[] = $this->node('delay-1', 'delay', ['duration' => 1, 'unit' => 'days']);
            $edges[] = ['id' => 'e2', 'source' => 'action-1', 'target' => 'delay-1'];
        }

        return VisualAutomation::factory()->for($this->user)->live()->create([
            'workflow' => ['nodes' => $nodes, 'edges' => $edges],
            'reentry' => $reentry,
            'reentry_wait_days' => $waitDays,
        ]);
    }

    private function unsubscribeAutomation(string $reentry = VisualAutomationReentry::NEVER): VisualAutomation
    {
        return VisualAutomation::factory()->for($this->user)->live()->create([
            'workflow' => [
                'nodes' => [
                    $this->node('trigger-1', 'trigger', ['trigger_type' => 'tag_added', 'value' => $this->tag->id]),
                    $this->node('action-1', 'action', ['action_type' => 'unsubscribe_contact']),
                ],
                'edges' => [['id' => 'e1', 'source' => 'trigger-1', 'target' => 'action-1']],
            ],
            'reentry' => $reentry,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function node(string $id, string $type, array $data = []): array
    {
        return ['id' => $id, 'type' => $type, 'position' => ['x' => 0, 'y' => 0], 'data' => $data];
    }
}

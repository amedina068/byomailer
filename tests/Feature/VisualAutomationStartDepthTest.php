<?php

namespace Tests\Feature;

use App\Enums\EnrollmentExitReason;
use App\Events\ContactClickedLink;
use App\Listeners\EnrollVisualAutomationsForClickedLink;
use App\Models\Contact;
use App\Models\Tag;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Models\VisualAutomationEnrollment;
use App\Services\VisualAutomationEngine;
use App\Support\VisualAutomationReentry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * The depth counter of start_automation. A trigger gives depth 0, and each
 * start adds 1. A start above VisualAutomationEngine::MAX_START_DEPTH is
 * skipped, so a loop with waits longer than the 10-minute guard stops too.
 */
class VisualAutomationStartDepthTest extends TestCase
{
    use RefreshDatabase;

    private VisualAutomationEngine $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->engine = app(VisualAutomationEngine::class);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function node(string $id, string $type, array $data = []): array
    {
        return ['id' => $id, 'type' => $type, 'position' => ['x' => 0, 'y' => 0], 'data' => $data];
    }

    /**
     * The trigger, an optional wait of one hour, then a start of the target.
     *
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, string>>}
     */
    private static function startWorkflow(?int $targetId, bool $wait): array
    {
        $nodes = [self::node('trigger-1', 'trigger', ['trigger_type' => 'tag_added'])];
        $edges = [];
        $previous = 'trigger-1';

        if ($wait) {
            $nodes[] = self::node('delay-1', 'delay', ['duration' => 1, 'unit' => 'hours']);
            $edges[] = ['id' => 'edge-delay', 'source' => $previous, 'target' => 'delay-1'];
            $previous = 'delay-1';
        }

        if ($targetId !== null) {
            $nodes[] = self::node('action-1', 'action', ['action_type' => 'start_automation', 'value' => $targetId]);
            $edges[] = ['id' => 'edge-action', 'source' => $previous, 'target' => 'action-1'];
        }

        return ['nodes' => $nodes, 'edges' => $edges];
    }

    private function automation(User $user, ?int $targetId = null, bool $wait = false): VisualAutomation
    {
        return VisualAutomation::factory()->for($user)->create([
            'status' => VisualAutomation::STATUS_LIVE,
            'reentry' => VisualAutomationReentry::AFTER_EXIT,
            'reentry_wait_days' => 0,
            'workflow' => self::startWorkflow($targetId, $wait),
        ]);
    }

    /**
     * Two automations that start each other after a wait of one hour. Each
     * wait is longer than the 10-minute guard.
     *
     * @return array{0: VisualAutomation, 1: VisualAutomation}
     */
    private function loop(User $user): array
    {
        $first = $this->automation($user);
        $second = $this->automation($user, $first->id, wait: true);
        $first->update(['workflow' => self::startWorkflow($second->id, true)]);

        return [$first, $second];
    }

    private function runHours(int $hours): void
    {
        for ($hour = 0; $hour < $hours; $hour++) {
            $this->engine->processAllPending();
            $this->travel(61)->minutes();
        }

        $this->engine->processAllPending();
    }

    /**
     * @return list<int>
     */
    private function depths(VisualAutomation $automation): array
    {
        return $automation->enrollments()->orderBy('id')->pluck('start_depth')->map(fn ($depth): int => (int) $depth)->all();
    }

    public function test_a_loop_with_long_waits_stops_at_the_depth_limit(): void
    {
        Log::spy();
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $contact = Contact::factory()->for($user)->create();
        [$first, $second] = $this->loop($user);

        $this->engine->enroll($first, $contact);
        $this->runHours(20);

        $this->assertSame(5, VisualAutomationEngine::MAX_START_DEPTH);
        $this->assertSame([0, 2, 4], $this->depths($first));
        $this->assertSame([1, 3, 5], $this->depths($second));
        $this->assertSame(0, VisualAutomationEnrollment::query()->where('status', 'active')->count());
        $last = $second->enrollments()->orderByDesc('id')->first();
        $this->assertSame('skipped', $last->steps()->where('node_id', 'action-1')->value('status'));
        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $message, array $context): bool => str_contains($message, 'chain of start_automation steps')
                && $context['target_visual_automation_id'] === $first->id
                && $context['start_depth'] === VisualAutomationEngine::MAX_START_DEPTH + 1,
        )->once();
    }

    public function test_a_chain_up_to_the_depth_limit_starts_each_automation(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $contact = Contact::factory()->for($user)->create();
        $chain = [$this->automation($user)];

        for ($link = 0; $link < VisualAutomationEngine::MAX_START_DEPTH; $link++) {
            array_unshift($chain, $this->automation($user, $chain[0]->id));
        }

        $this->engine->enroll($chain[0], $contact);

        foreach ($chain as $automation) {
            $this->engine->processAllPending();
        }

        foreach ($chain as $depth => $automation) {
            $this->assertSame([$depth], $this->depths($automation), "Automation {$depth} of the chain");
        }

        $this->assertSame(0, VisualAutomationEnrollment::query()->where('status', 'active')->count());
    }

    public function test_an_enrollment_from_a_trigger_starts_at_depth_zero_after_a_chain_hit_the_limit(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $contact = Contact::factory()->for($user)->create();
        [$first, $second] = $this->loop($user);

        $this->engine->enroll($first, $contact);
        $this->runHours(20);

        $again = $this->engine->enroll($first, $contact);
        $this->runHours(1);

        $this->assertNotNull($again);
        $this->assertSame(0, (int) $again->refresh()->start_depth);
        $this->assertSame('completed', $again->steps()->where('node_id', 'action-1')->value('status'));
        $this->assertSame([1, 3, 5, 1], $this->depths($second));
    }

    public function test_an_enrollment_from_a_start_takes_the_depth_of_its_source_and_not_of_an_earlier_enrollment(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $contact = Contact::factory()->for($user)->create();
        $target = $this->automation($user);
        $source = $this->automation($user, $target->id);
        $this->engine->enroll($target, $contact);
        $this->engine->processAllPending();
        $this->travel(VisualAutomationEngine::START_AUTOMATION_GUARD_MINUTES + 1)->minutes();

        $this->engine->enroll($source, $contact);
        $this->engine->processAllPending();

        $this->assertSame([0], $this->depths($source));
        $this->assertSame([0, 1], $this->depths($target));
    }

    public function test_a_link_clicked_trigger_gives_depth_zero_and_its_start_gives_depth_one(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $contact = Contact::factory()->for($user)->create();
        $target = $this->automation($user);
        $source = $this->automation($user, $target->id);
        $workflow = $source->workflow;
        $workflow['nodes'][0]['data'] = ['trigger_type' => 'link_clicked', 'link_name' => 'pricing'];
        $source->update(['workflow' => $workflow]);

        app(EnrollVisualAutomationsForClickedLink::class)->handle(new ContactClickedLink($contact, 'pricing'));
        $this->engine->processAllPending();

        $this->assertSame([0], $this->depths($source));
        $this->assertSame([1], $this->depths($target));
    }

    public function test_a_goal_ends_a_started_enrollment_and_keeps_its_depth(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $contact = Contact::factory()->for($user)->create();
        $goalTag = Tag::factory()->for($user)->create();
        $contact->tags()->attach($goalTag->id);
        $last = $this->automation($user);
        $target = $this->automation($user, $last->id, wait: true);
        $target->update(['workflow' => [...$target->workflow, 'goals' => [['type' => 'has_tag', 'value' => $goalTag->id]]]]);
        $source = $this->automation($user, $target->id);

        $this->engine->enroll($source, $contact);
        $this->runHours(2);

        $started = $target->enrollments()->sole();
        $this->assertSame(1, (int) $started->start_depth);
        $this->assertSame(EnrollmentExitReason::Goal, $started->exit_reason);
        $this->assertSame([], $this->depths($last));
    }
}

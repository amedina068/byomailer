<?php

namespace Tests\Feature;

use App\Enums\SequenceStatus;
use App\Models\Contact;
use App\Models\ContactMail;
use App\Models\Sequence;
use App\Models\SequenceStep;
use App\Models\User;
use App\Support\Tenant;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SequenceShowStatsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Sequence $sequence;

    /**
     * @var array{SequenceStep, SequenceStep, SequenceStep}
     */
    private array $steps;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        [$this->sequence, $this->steps] = $this->sequenceWithMails($this->user);
    }

    public function test_the_first_response_does_not_read_the_mails(): void
    {
        $queries = [];

        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            if (str_contains($query->sql, 'contact_mails')) {
                $queries[] = $query->sql;
            }
        });

        // A prefetch from a sequence card gets this same response.
        $this->actingAs($this->user)
            ->get(route('sequences.show', $this->sequence))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('sequences/Show')
                ->has('sequence.steps', 3)
                ->missing('stats')
                ->missing('statusImpact'));

        $this->assertSame([], $queries);
    }

    public function test_the_deferred_stats_count_a_contact_in_many_steps_one_time_for_the_sequence(): void
    {
        [$first, $second, $third] = $this->steps;

        $this->assertDeferredStats($this->user, $this->sequence, fn (Assert $page) => $page
            ->where('stats.sequence', ['contacts' => 4, 'completed' => 1, 'unsubscribed' => 1, 'clicked' => 2])
            // A contact counts in the last step that it reached. The contact that finished counts in no step.
            ->where("stats.steps.{$first->id}", ['contacts' => 1, 'unsubscribed' => 0, 'clicked' => 2])
            ->where("stats.steps.{$second->id}", ['contacts' => 1, 'unsubscribed' => 0, 'clicked' => 2])
            ->where("stats.steps.{$third->id}", ['contacts' => 1, 'unsubscribed' => 1, 'clicked' => 1])
            ->where('stats.sequenceMails.total', 9)
            ->where('stats.sequenceMails.sent', 7)
            ->where('stats.sequenceMails.delivered', 6)
            ->where('stats.sequenceMails.pending', 1)
            ->where('stats.sequenceMails.skipped', 1)
            ->where('stats.sequenceMails.opened', 6)
            ->where('stats.sequenceMails.bounced', 1)
            ->where('stats.sequenceMails.unsubscribed', 1)
            ->where('stats.sequenceMails.complained', 0)
            ->where('stats.sequenceMails.delivery_rate', 85.7)
            ->where('stats.sequenceMails.open_rate', 85.7)
            ->where('stats.sequenceMails.unsubscribe_rate', 14.3)
            ->where("stats.stepMails.{$first->id}.total", 4)
            ->where("stats.stepMails.{$first->id}.bounced", 1)
            ->where("stats.stepMails.{$second->id}.total", 3)
            ->where("stats.stepMails.{$second->id}.pending", 1)
            ->where("stats.stepMails.{$third->id}.total", 2)
            ->where("stats.stepMails.{$third->id}.skipped", 1)
            ->where("stats.stepMails.{$third->id}.unsubscribed", 1));
    }

    public function test_the_stats_of_one_client_do_not_have_the_mails_of_another_client(): void
    {
        $otherUser = User::factory()->create();
        [$otherSequence] = $this->sequenceWithMails($otherUser);

        // A mail row of the other client that points to a step of this client.
        Tenant::run($otherUser->client_id, fn () => ContactMail::factory()
            ->clicked()
            ->for(Contact::factory()->for($otherUser))
            ->forSequenceStep($this->steps[0])
            ->create());

        $this->assertDeferredStats($this->user, $this->sequence, fn (Assert $page) => $page
            ->where('stats.sequence', ['contacts' => 4, 'completed' => 1, 'unsubscribed' => 1, 'clicked' => 2])
            ->where('stats.sequenceMails.total', 9)
            ->where("stats.steps.{$this->steps[0]->id}.contacts", 1));

        $this->actingAs($this->user)->get(route('sequences.show', $otherSequence))->assertNotFound();
    }

    public function test_a_sequence_with_no_steps_has_zero_stats(): void
    {
        $empty = Sequence::factory()->for($this->user)->create();

        $this->assertDeferredStats($this->user, $empty, fn (Assert $page) => $page
            ->where('stats.sequence', ['contacts' => 0, 'completed' => 0, 'unsubscribed' => 0, 'clicked' => 0])
            ->where('stats.steps', [])
            ->where('stats.stepMails', [])
            ->where('stats.sequenceMails.total', 0)
            ->where('stats.sequenceMails.open_rate', null));
    }

    /**
     * Three steps and four contacts:
     *
     * - The first contact got the three steps, clicked each one and finished.
     * - The second contact got the three steps, and the third step was skipped.
     *   It clicked two steps. It did not finish.
     * - The third contact got two steps, and the second mail is pending.
     * - The fourth contact got one step, and the mail bounced.
     *
     * @return array{Sequence, array{SequenceStep, SequenceStep, SequenceStep}}
     */
    private function sequenceWithMails(User $user): array
    {
        return Tenant::run($user->client_id, function () use ($user): array {
            $sequence = Sequence::factory()->for($user)->create(['status' => SequenceStatus::Live]);
            // The delay sets the order of the steps, not the id.
            $third = SequenceStep::factory()->for($sequence)->create(['delay_days' => 5, 'delay_type' => 'days']);
            $first = SequenceStep::factory()->for($sequence)->create(['delay_days' => 1, 'delay_type' => 'hours']);
            $second = SequenceStep::factory()->for($sequence)->create(['delay_days' => 2, 'delay_type' => 'days']);
            [$finished, $skipped, $waiting, $bounced] = Contact::factory()->for($user)->count(4)->create();

            $sequence->contacts()->attach($finished, ['completed_at' => now()]);
            $sequence->contacts()->attach([$skipped->id, $waiting->id, $bounced->id]);

            $mail = fn (Contact $contact, SequenceStep $step) => ContactMail::factory()->for($contact)->forSequenceStep($step);

            $mail($finished, $first)->clicked()->create();
            $mail($finished, $second)->clicked()->create();
            $mail($finished, $third)->clicked()->create(['unsubscribed_at' => now()]);
            $mail($skipped, $first)->clicked()->create();
            $mail($skipped, $second)->clicked()->create();
            $mail($skipped, $third)->skipped()->create();
            $mail($waiting, $first)->opened()->create();
            $mail($waiting, $second)->pending()->create();
            $mail($bounced, $first)->bounced()->create();

            return [$sequence, [$first, $second, $third]];
        });
    }

    /**
     * @param  Closure(Assert): mixed  $assert
     */
    private function assertDeferredStats(User $user, Sequence $sequence, Closure $assert): void
    {
        $this->actingAs($user)
            ->get(route('sequences.show', $sequence))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->loadDeferredProps('default', $assert));
    }
}

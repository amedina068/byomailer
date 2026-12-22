<?php

namespace Tests\Feature;

use App\Enums\EnrollmentExitReason;
use App\Models\Contact;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Models\VisualAutomationEnrollment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The contacts page of a visual automation counts and filters the contacts
 * that met a goal (converted) and an exit condition (exited). The counts
 * are counts of contacts, not of enrollments.
 */
class VisualAutomationGoalReportTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private VisualAutomation $automation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->automation = VisualAutomation::factory()->for($this->user)->create(['reentry' => 'after_exit']);
    }

    private function enroll(Contact $contact, ?EnrollmentExitReason $reason, string $status = 'completed'): void
    {
        VisualAutomationEnrollment::factory()->for($this->automation)->create([
            'contact_id' => $contact->id,
            'status' => $status,
            'completed_at' => $status === 'completed' ? now() : null,
            'exit_reason' => $reason,
        ]);
    }

    private function contact(string $name): Contact
    {
        return Contact::factory()->for($this->user)->create(['name' => $name]);
    }

    public function test_the_stats_count_converted_and_exited_contacts_one_time_each(): void
    {
        // Ana converted two times and is in the automation again now.
        $ana = $this->contact('Ana');
        $this->enroll($ana, EnrollmentExitReason::Goal);
        $this->enroll($ana, EnrollmentExitReason::Goal);
        $this->enroll($ana, null, 'active');
        $this->enroll($this->contact('Bea'), EnrollmentExitReason::ExitCondition);
        $this->enroll($this->contact('Cy'), null);

        $this->actingAs($this->user)
            ->get(route('visual-automations.contacts.index', $this->automation))
            ->assertInertia(fn (Assert $page) => $page
                ->where('stats.contacts', 3)
                ->where('stats.active', 1)
                ->where('stats.completed', 2)
                ->where('stats.converted', 1)
                ->where('stats.exited', 1));
    }

    public function test_the_converted_and_exited_filters_list_only_those_contacts(): void
    {
        $ana = $this->contact('Ana');
        $bea = $this->contact('Bea');
        $this->enroll($ana, EnrollmentExitReason::Goal);
        $this->enroll($bea, EnrollmentExitReason::ExitCondition);
        $this->enroll($this->contact('Cy'), null);

        foreach (['converted' => $ana, 'exited' => $bea] as $filter => $contact) {
            $this->actingAs($this->user)
                ->get(route('visual-automations.contacts.index', [$this->automation, 'filter' => $filter]))
                ->assertInertia(fn (Assert $page) => $page
                    ->where('filter', $filter)
                    ->has('contacts.data', 1)
                    ->where('contacts.data.0.id', $contact->id));
        }
    }

    public function test_the_page_of_another_client_is_not_found(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('visual-automations.contacts.index', [$this->automation, 'filter' => 'converted']))
            ->assertNotFound();
    }
}

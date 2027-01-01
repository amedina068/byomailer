<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Models\VisualAutomationContactStep;
use App\Models\VisualAutomationEnrollment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * A contact can have several enrollments in one automation after a
 * re-entry. The report pages count each contact one time and show the
 * newest enrollment of the contact.
 */
class VisualAutomationReentryReportTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private VisualAutomation $automation;

    private Contact $returning;

    private Contact $finished;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->automation = VisualAutomation::factory()->for($this->user)->create([
            'reentry' => 'after_exit',
            'workflow' => [
                'nodes' => [
                    ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => ['trigger_type' => 'tag_added', 'value' => null]],
                    ['id' => 'delay-1', 'type' => 'delay', 'position' => ['x' => 0, 'y' => 280], 'data' => ['duration' => 1, 'unit' => 'days']],
                ],
                'edges' => [['id' => 'edge-1', 'source' => 'trigger-1', 'target' => 'delay-1']],
            ],
        ]);

        // Ana finished the workflow two times and is in it again now.
        $this->returning = Contact::factory()->for($this->user)->create(['name' => 'Ana']);
        $this->enroll($this->returning, 'completed', VisualAutomationContactStep::STATUS_COMPLETED);
        $this->enroll($this->returning, 'completed', VisualAutomationContactStep::STATUS_COMPLETED);
        $this->enroll($this->returning, 'active', VisualAutomationContactStep::STATUS_WAITING);

        // Bea finished the workflow one time.
        $this->finished = Contact::factory()->for($this->user)->create(['name' => 'Bea']);
        $this->enroll($this->finished, 'completed', VisualAutomationContactStep::STATUS_COMPLETED);
    }

    public function test_the_contacts_page_lists_each_contact_one_time_with_the_newest_status(): void
    {
        $this->actingAs($this->user)->get(route('visual-automations.contacts.index', $this->automation))
            ->assertInertia(fn (Assert $page) => $page
                ->has('contacts.data', 2)
                ->where('contacts.data.0.id', $this->returning->id)
                ->where('contacts.data.0.enrollment_status', 'active')
                ->where('contacts.data.1.id', $this->finished->id)
                ->where('contacts.data.1.enrollment_status', 'completed'));
    }

    public function test_the_contacts_page_counts_contacts_not_enrollments(): void
    {
        $this->actingAs($this->user)->get(route('visual-automations.contacts.index', $this->automation))
            ->assertInertia(fn (Assert $page) => $page
                ->where('stats.contacts', 2)
                ->where('stats.active', 1)
                ->where('stats.completed', 1));
    }

    public function test_the_dashboard_pages_count_contacts_not_enrollments(): void
    {
        $this->actingAs($this->user)->get(route('visual-automations.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('automations', 1)
                ->where('automations.0.enrollments_count', 2));
        $this->actingAs($this->user)->get(route('visual-automations.show', $this->automation))
            ->assertInertia(fn (Assert $page) => $page->where('automation.enrollments_count', 2));
        $this->actingAs($this->user)->get(route('visual-automations.contacts.index', $this->automation))
            ->assertInertia(fn (Assert $page) => $page->where('automation.enrollments_count', 2));
    }

    public function test_the_dashboard_count_reads_only_the_automations_of_the_client(): void
    {
        $stranger = User::factory()->create();
        $foreign = VisualAutomation::factory()->for($stranger)->create();
        VisualAutomationEnrollment::factory()->for($foreign)->count(3)->create();

        $this->actingAs($this->user)->get(route('visual-automations.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('automations', 1)
                ->where('automations.0.id', $this->automation->id)
                ->where('automations.0.enrollments_count', 2));
        $this->actingAs($stranger)->get(route('visual-automations.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('automations', 1)
                ->where('automations.0.enrollments_count', 3));
    }

    public function test_the_completed_filter_uses_the_newest_enrollment(): void
    {
        $this->actingAs($this->user)->get(route('visual-automations.contacts.index', [$this->automation, 'filter' => 'completed']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('contacts.data', 1)
                ->where('contacts.data.0.id', $this->finished->id));
    }

    public function test_the_active_filter_lists_the_contact_that_entered_again(): void
    {
        $this->actingAs($this->user)->get(route('visual-automations.contacts.index', [$this->automation, 'filter' => 'active']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('contacts.data', 1)
                ->where('contacts.data.0.id', $this->returning->id));
    }

    public function test_the_builder_counts_only_the_open_steps_at_each_node(): void
    {
        $this->actingAs($this->user)->get(route('visual-automations.show', $this->automation))
            ->assertInertia(fn (Assert $page) => $page->where('nodeStepCounts', ['delay-1' => 1]));
    }

    public function test_the_node_page_counts_contacts_not_enrollments(): void
    {
        $this->actingAs($this->user)->get(route('visual-automations.nodes.contacts.index', [$this->automation, 'delay-1']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('contacts.data', 2)
                ->where('stats.contacts', 2)
                ->where('stats.active', 1)
                ->where('stats.completed', 2));
    }

    public function test_the_report_does_not_show_the_enrollments_of_another_client(): void
    {
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->get(route('visual-automations.contacts.index', $this->automation))
            ->assertNotFound();
        $this->actingAs($stranger)->get(route('visual-automations.nodes.contacts.index', [$this->automation, 'delay-1']))
            ->assertNotFound();
    }

    private function enroll(Contact $contact, string $status, string $stepStatus): void
    {
        $enrollment = VisualAutomationEnrollment::factory()->for($this->automation)->create([
            'contact_id' => $contact->id,
            'status' => $status,
            'completed_at' => $status === 'completed' ? now() : null,
        ]);

        $enrollment->steps()->create(['node_id' => 'delay-1', 'status' => $stepStatus]);
    }
}

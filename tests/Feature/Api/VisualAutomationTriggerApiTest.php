<?php

namespace Tests\Feature\Api;

use App\Enums\UserRole;
use App\Models\Contact;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Models\VisualAutomationEnrollment;
use App\Support\VisualAutomationReentry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * An API call starts a visual automation for one contact through the API
 * trigger of the workflow.
 */
class VisualAutomationTriggerApiTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Contact $contact;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->contact = Contact::factory()->for($this->user)->create(['email' => 'ana@example.com']);
        Sanctum::actingAs($this->user, ['*']);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function trigger(VisualAutomation $automation, array $body): TestResponse
    {
        return $this->postJson("/api/v1/visual-automations/{$automation->id}/trigger", $body);
    }

    /**
     * @param  list<string>  $triggerTypes
     */
    private function automation(array $triggerTypes = ['api'], string $status = VisualAutomation::STATUS_LIVE, ?User $user = null): VisualAutomation
    {
        $nodes = [];
        $edges = [];

        foreach ($triggerTypes as $index => $type) {
            $nodes[] = ['id' => "t{$index}", 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => ['trigger_type' => $type, 'value' => null]];
            $nodes[] = ['id' => "a{$index}", 'type' => 'action', 'position' => ['x' => 0, 'y' => 0], 'data' => ['action_type' => 'unsubscribe_contact', 'value' => null]];
            $edges[] = ['id' => "e{$index}", 'source' => "t{$index}", 'target' => "a{$index}"];
        }

        return VisualAutomation::factory()->for($user ?? $this->user)->create([
            'status' => $status,
            'workflow' => ['nodes' => $nodes, 'edges' => $edges],
        ]);
    }

    private function enrollmentOf(VisualAutomation $automation, Contact $contact): ?VisualAutomationEnrollment
    {
        return VisualAutomationEnrollment::query()
            ->where('visual_automation_id', $automation->id)
            ->where('contact_id', $contact->id)
            ->first();
    }

    public function test_a_contact_id_enrolls_the_contact_through_the_api_trigger(): void
    {
        $automation = $this->automation(['tag_added', 'api']);

        $response = $this->trigger($automation, ['contact_id' => $this->contact->id]);

        $enrollment = $this->enrollmentOf($automation, $this->contact);
        $response->assertCreated()
            ->assertJsonPath('data.enrolled', true)
            ->assertJsonPath('data.enrollment_id', $enrollment->id)
            ->assertJsonPath('data.contact_id', $this->contact->id)
            ->assertJsonPath('data.visual_automation_id', $automation->id);
        $this->assertSame('a1', $enrollment->steps()->sole()->node_id);
    }

    public function test_an_exact_email_enrolls_the_contact(): void
    {
        $automation = $this->automation();

        $this->trigger($automation, ['email' => 'ana@example.com'])->assertCreated();

        $this->assertNotNull($this->enrollmentOf($automation, $this->contact));
    }

    public function test_a_second_call_does_not_enroll_the_contact_again(): void
    {
        $automation = $this->automation();
        $this->trigger($automation, ['contact_id' => $this->contact->id])->assertCreated();

        $response = $this->trigger($automation, ['contact_id' => $this->contact->id]);

        $response->assertOk()
            ->assertJsonPath('data.enrolled', false)
            ->assertJsonPath('data.enrollment_id', $this->enrollmentOf($automation, $this->contact)->id);
        $this->assertSame(1, VisualAutomationEnrollment::query()->where('visual_automation_id', $automation->id)->count());
    }

    private function endedEnrollment(VisualAutomation $automation, int $daysAgo): VisualAutomationEnrollment
    {
        return VisualAutomationEnrollment::query()->create([
            'visual_automation_id' => $automation->id,
            'contact_id' => $this->contact->id,
            'status' => 'completed',
            'enrolled_at' => now()->subDays($daysAgo + 1),
            'completed_at' => now()->subDays($daysAgo),
        ]);
    }

    public function test_a_blocked_call_returns_the_newest_enrollment(): void
    {
        $automation = $this->automation();
        $this->endedEnrollment($automation, 5);
        $newest = $this->endedEnrollment($automation, 1);

        $this->trigger($automation, ['contact_id' => $this->contact->id])
            ->assertOk()
            ->assertJsonPath('data.enrolled', false)
            ->assertJsonPath('data.enrollment_id', $newest->id);
    }

    public function test_re_entry_lets_the_api_trigger_enroll_the_contact_again(): void
    {
        $automation = $this->automation();
        $automation->update(['reentry' => VisualAutomationReentry::AFTER_EXIT, 'reentry_wait_days' => 0]);
        $ended = $this->endedEnrollment($automation, 1);

        $response = $this->trigger($automation, ['contact_id' => $this->contact->id]);

        $response->assertCreated()->assertJsonPath('data.enrolled', true);
        $this->assertNotSame($ended->id, $response->json('data.enrollment_id'));
        $this->assertSame(2, VisualAutomationEnrollment::query()->where('visual_automation_id', $automation->id)->count());
    }

    public function test_a_draft_automation_returns_422(): void
    {
        $automation = $this->automation(['api'], VisualAutomation::STATUS_DRAFT);

        $this->trigger($automation, ['contact_id' => $this->contact->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['visual_automation' => 'The automation is not live. Set it live, then try again.']);

        $this->assertNull($this->enrollmentOf($automation, $this->contact));
    }

    public function test_an_automation_without_an_api_trigger_returns_422(): void
    {
        $automation = $this->automation(['contact_subscribed']);

        $this->trigger($automation, ['contact_id' => $this->contact->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['visual_automation' => 'The automation has no API trigger. Add an API trigger to the workflow, then try again.']);

        $this->assertNull($this->enrollmentOf($automation, $this->contact));
    }

    public function test_an_unknown_contact_id_returns_422(): void
    {
        $automation = $this->automation();

        $this->trigger($automation, ['contact_id' => $this->contact->id + 1000])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['contact_id' => 'No contact of your account has this id.']);
    }

    public function test_an_unknown_email_returns_422(): void
    {
        $automation = $this->automation();

        $this->trigger($automation, ['email' => 'nobody@example.com'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email' => 'No contact of your account has this email.']);
    }

    public function test_the_body_needs_a_contact_id_or_an_email_but_not_both(): void
    {
        $automation = $this->automation();

        $this->trigger($automation, [])->assertUnprocessable()->assertJsonValidationErrors(['contact_id', 'email']);
        $this->trigger($automation, ['contact_id' => $this->contact->id, 'email' => 'ana@example.com'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('contact_id');
    }

    public function test_an_unsubscribed_contact_returns_422(): void
    {
        $automation = $this->automation();
        $this->contact->update(['unsubscribed_at' => now()]);

        $this->trigger($automation, ['contact_id' => $this->contact->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['contact_id' => 'The contact is unsubscribed. An automation cannot start for it.']);

        $this->assertNull($this->enrollmentOf($automation, $this->contact));
    }

    public function test_the_automation_of_another_client_returns_404(): void
    {
        $automation = $this->automation(['api'], VisualAutomation::STATUS_LIVE, User::factory()->create());

        $this->trigger($automation, ['contact_id' => $this->contact->id])->assertNotFound();

        $this->assertNull($this->enrollmentOf($automation, $this->contact));
    }

    public function test_the_contact_of_another_client_is_not_found(): void
    {
        $automation = $this->automation();
        $other = Contact::factory()->for(User::factory()->create())->create(['email' => 'other@example.com']);

        $this->trigger($automation, ['contact_id' => $other->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('contact_id');
        $this->trigger($automation, ['email' => 'other@example.com'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        $this->assertSame(0, VisualAutomationEnrollment::query()->count());
    }

    public function test_a_request_without_a_token_returns_401(): void
    {
        $automation = $this->automation();
        $this->app['auth']->forgetGuards();

        $this->trigger($automation, ['contact_id' => $this->contact->id])->assertUnauthorized();
    }

    public function test_a_viewer_cannot_start_an_automation(): void
    {
        $automation = $this->automation();
        $viewer = User::factory()->create(['role' => UserRole::Viewer->value, 'client_id' => $this->user->client_id]);
        Sanctum::actingAs($viewer, ['*']);

        $this->trigger($automation, ['contact_id' => $this->contact->id])->assertForbidden();

        $this->assertNull($this->enrollmentOf($automation, $this->contact));
    }

    public function test_the_endpoint_has_a_rate_limit_for_each_user(): void
    {
        $automation = $this->automation();

        for ($i = 0; $i < 60; $i++) {
            $this->trigger($automation, ['contact_id' => $this->contact->id])->assertSuccessful();
        }

        $this->trigger($automation, ['contact_id' => $this->contact->id])->assertTooManyRequests();
    }
}

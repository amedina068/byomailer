<?php

namespace Tests\Feature;

use App\Actions\DeleteVisualAutomation;
use App\Enums\IdentityStatus;
use App\Models\Message;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Models\VisualAutomationEmail;
use App\Services\SendableContentCheck;
use App\Services\VisualAutomationStatusService;
use App\Support\EmailIdentityUsage;
use App\Support\VisualAutomationEmailRules;
use App\Support\VisualAutomationWorkflowCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsVisualAutomationEmails;
use Tests\TestCase;

/**
 * The save, activation, sender and delete rules of the send_email node.
 */
class VisualAutomationEmailValidationTest extends TestCase
{
    use BuildsVisualAutomationEmails;
    use RefreshDatabase;

    public function test_a_save_accepts_a_node_with_no_email_yet(): void
    {
        ['automation' => $automation] = $this->automationWithEmail(VisualAutomation::STATUS_DRAFT);

        $this->save($automation, $this->emailWorkflow(null))->assertSessionHasNoErrors();

        $this->assertNull($automation->fresh()->findNode('email-1')['data']['value']);
    }

    public function test_a_new_automation_accepts_a_node_with_no_email(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('visual-automations.store'), ['name' => 'Welcome', 'workflow' => $this->emailWorkflow(null)])
            ->assertSessionHasNoErrors();
    }

    public function test_a_new_automation_refuses_a_node_with_an_email(): void
    {
        ['user' => $user, 'email' => $email] = $this->automationWithEmail(VisualAutomation::STATUS_DRAFT);

        $this->actingAs($user)
            ->post(route('visual-automations.store'), ['name' => 'Copy', 'workflow' => $this->emailWorkflow($email->id)])
            ->assertSessionHasErrors(['workflow.nodes.1.data.value' => VisualAutomationEmailRules::NOT_FOUND_MESSAGE]);
    }

    public function test_a_save_accepts_the_email_of_the_node(): void
    {
        ['automation' => $automation, 'email' => $email] = $this->automationWithEmail(VisualAutomation::STATUS_DRAFT);

        $this->save($automation, $this->emailWorkflow($email->id))->assertSessionHasNoErrors();
    }

    public function test_a_save_refuses_the_email_of_another_client(): void
    {
        ['automation' => $automation] = $this->automationWithEmail(VisualAutomation::STATUS_DRAFT);
        $other = VisualAutomationEmail::factory()
            ->for(VisualAutomation::factory()->for(User::factory()))
            ->create(['node_id' => 'email-1']);

        $this->save($automation, $this->emailWorkflow($other->id))
            ->assertSessionHasErrors(['workflow.nodes.1.data.value' => VisualAutomationEmailRules::NOT_FOUND_MESSAGE]);
    }

    public function test_a_save_refuses_the_email_of_another_automation_of_the_client(): void
    {
        ['user' => $user, 'automation' => $automation] = $this->automationWithEmail(VisualAutomation::STATUS_DRAFT);
        $other = VisualAutomationEmail::factory()
            ->for(VisualAutomation::factory()->for($user))
            ->create(['node_id' => 'email-1']);

        $this->save($automation, $this->emailWorkflow($other->id))
            ->assertSessionHasErrors(['workflow.nodes.1.data.value' => VisualAutomationEmailRules::NOT_FOUND_MESSAGE]);
    }

    public function test_a_save_refuses_the_email_of_another_node(): void
    {
        ['automation' => $automation] = $this->automationWithEmail(VisualAutomation::STATUS_DRAFT);
        $other = VisualAutomationEmail::factory()->for($automation)->create(['node_id' => 'email-2']);

        $this->save($automation, $this->emailWorkflow($other->id))
            ->assertSessionHasErrors(['workflow.nodes.1.data.value' => VisualAutomationEmailRules::NOT_FOUND_MESSAGE]);
    }

    public function test_a_save_refuses_a_deleted_email(): void
    {
        ['automation' => $automation, 'email' => $email] = $this->automationWithEmail(VisualAutomation::STATUS_DRAFT);
        $email->delete();

        $this->save($automation, $this->emailWorkflow($email->id))
            ->assertSessionHasErrors(['workflow.nodes.1.data.value' => VisualAutomationEmailRules::NOT_FOUND_MESSAGE]);
    }

    public function test_the_activation_accepts_a_complete_email(): void
    {
        ['automation' => $automation] = $this->automationWithEmail(VisualAutomation::STATUS_DRAFT);

        $this->assertSame([], $this->problems($automation));
    }

    public function test_the_activation_refuses_a_node_with_no_email(): void
    {
        ['automation' => $automation] = $this->automationWithEmail(VisualAutomation::STATUS_DRAFT);
        $automation->update(['workflow' => $this->emailWorkflow(null)]);

        $this->assertSame(['Step 2 (Action): '.VisualAutomationEmailRules::NO_EMAIL_MESSAGE], $this->problems($automation));
    }

    public function test_the_activation_refuses_an_email_with_no_subject(): void
    {
        ['automation' => $automation, 'email' => $email] = $this->automationWithEmail(VisualAutomation::STATUS_DRAFT);
        $email->message->update(['subject' => ' ']);

        $this->assertSame(['Step 2 (Action): '.SendableContentCheck::SUBJECT_MESSAGE], $this->problems($automation));
    }

    public function test_the_activation_refuses_an_email_with_no_content(): void
    {
        ['automation' => $automation, 'email' => $email] = $this->automationWithEmail(VisualAutomation::STATUS_DRAFT);
        $email->message->update(['html_content' => '<p> </p>', 'text_content' => '']);

        $this->assertSame(['Step 2 (Action): '.SendableContentCheck::CONTENT_MESSAGE], $this->problems($automation));
    }

    public function test_the_activation_refuses_a_sender_that_is_not_verified(): void
    {
        ['automation' => $automation, 'email' => $email] = $this->automationWithEmail(VisualAutomation::STATUS_DRAFT);
        $email->message->emailIdentity->update(['identity_status' => IdentityStatus::Pending]);

        $this->assertSame(['Step 2 (Action): '.VisualAutomationEmailRules::SENDER_MESSAGE], $this->problems($automation));
    }

    public function test_the_activation_refuses_an_email_with_no_sender(): void
    {
        ['automation' => $automation, 'email' => $email] = $this->automationWithEmail(VisualAutomation::STATUS_DRAFT);
        $email->message->update(['email_identity_id' => null]);

        $this->assertSame(['Step 2 (Action): '.VisualAutomationEmailRules::SENDER_MESSAGE], $this->problems($automation));
    }

    public function test_the_status_endpoint_refuses_an_incomplete_email(): void
    {
        ['user' => $user, 'automation' => $automation, 'email' => $email] = $this->automationWithEmail(VisualAutomation::STATUS_DRAFT);
        $email->message->update(['subject' => '']);

        $this->actingAs($user)
            ->patch(route('visual-automations.status.update', $automation), ['status' => 'live'])
            ->assertSessionHasErrors('status');

        $this->assertSame(VisualAutomation::STATUS_DRAFT, $automation->fresh()->status);
    }

    public function test_a_live_automation_keeps_its_sender_identity(): void
    {
        ['user' => $user, 'automation' => $automation, 'email' => $email] = $this->automationWithEmail();
        $identity = $email->message->emailIdentity;

        $this->assertSame([['id' => $automation->id, 'name' => $automation->name]], EmailIdentityUsage::of($identity)['visual_automations']);

        $this->actingAs($user)
            ->from(route('identities.show', $identity))
            ->delete(route('identities.destroy', $identity))
            ->assertSessionHasErrors('identity');

        $this->assertDatabaseHas('email_identities', ['id' => $identity->id]);
    }

    public function test_a_paused_automation_does_not_keep_its_sender_identity(): void
    {
        ['user' => $user, 'email' => $email] = $this->automationWithEmail(VisualAutomation::STATUS_DRAFT);
        $identity = $email->message->emailIdentity;

        $this->assertSame([], EmailIdentityUsage::of($identity)['visual_automations']);

        $this->actingAs($user)->delete(route('identities.destroy', $identity))->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('email_identities', ['id' => $identity->id]);
    }

    public function test_a_deleted_automation_deletes_its_emails_and_their_messages(): void
    {
        ['automation' => $automation, 'email' => $email] = $this->automationWithEmail(VisualAutomation::STATUS_DRAFT);
        $messageId = $email->message->id;

        app(DeleteVisualAutomation::class)->handle($automation);

        $this->assertDatabaseMissing('visual_automation_emails', ['id' => $email->id]);
        $this->assertNull(Message::withoutGlobalScopes()->find($messageId));
    }

    public function test_the_workflow_catalog_lists_the_send_email_action(): void
    {
        $this->assertContains('send_email', VisualAutomationWorkflowCatalog::kinds('action'));
        $this->assertSame('email', VisualAutomationWorkflowCatalog::recordOf('send_email'));
    }

    /**
     * @param  array<string, mixed>  $workflow
     */
    private function save(VisualAutomation $automation, array $workflow): TestResponse
    {
        return $this->actingAs($automation->user)
            ->from(route('visual-automations.show', $automation))
            ->put(route('visual-automations.update', $automation), ['name' => 'Flow', 'workflow' => $workflow]);
    }

    /**
     * @return list<string>
     */
    private function problems(VisualAutomation $automation): array
    {
        return app(VisualAutomationStatusService::class)->activationProblems($automation->fresh());
    }
}

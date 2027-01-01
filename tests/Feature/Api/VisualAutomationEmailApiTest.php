<?php

namespace Tests\Feature\Api;

use App\Actions\UpdateVisualAutomation;
use App\Enums\UserRole;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Models\VisualAutomationEmail;
use App\Services\VisualAutomationEngine;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Context;
use Laravel\Sanctum\Sanctum;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\Concerns\BuildsVisualAutomationEmails;
use Tests\TestCase;

class VisualAutomationEmailApiTest extends TestCase
{
    use BuildsVisualAutomationEmails;
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;

    public function test_index_lists_the_emails_with_their_numbers(): void
    {
        ['user' => $user, 'automation' => $automation, 'email' => $email, 'contact' => $contact] = $this->automationWithEmail();
        $this->fakeEmailSends();
        app(VisualAutomationEngine::class)->enroll($automation, $contact);
        app(VisualAutomationEngine::class)->processAllPending();
        Sanctum::actingAs($user, ['*']);

        $this->getJson("/api/v1/visual-automations/{$automation->id}/emails")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $email->id)
            ->assertJsonPath('data.0.node_id', 'email-1')
            ->assertJsonPath('data.0.subject', $email->message->subject)
            ->assertJsonPath('data.0.sender.verified', true)
            ->assertJsonPath('data.0.stats.sent', 1)
            ->assertJsonPath('data.0.stats.opened', 0);
    }

    public function test_update_creates_the_email_of_a_node_from_markdown(): void
    {
        ['user' => $user, 'automation' => $automation, 'email' => $existing] = $this->automationWithEmail(VisualAutomation::STATUS_DRAFT);
        Sanctum::actingAs($user, ['*']);

        $response = $this->putJson("/api/v1/visual-automations/{$automation->id}/emails/action-2", [
            'subject' => 'Day two',
            'markdown_content' => "Hello\n\n[Unsubscribe]({{ unsubscribe_url }})",
            'email_identity_id' => $existing->message->email_identity_id,
        ])->assertCreated();

        $email = VisualAutomationEmail::query()->where('node_id', 'action-2')->firstOrFail();
        $response->assertJsonPath('data.id', $email->id)
            ->assertJsonPath('data.subject', 'Day two')
            ->assertJsonPath('data.stats.sent', 0);
        $this->assertStringContainsString('href="{{ unsubscribe_url }}"', $email->message->html_content);
    }

    public function test_update_changes_only_the_fields_that_it_gets(): void
    {
        ['user' => $user, 'automation' => $automation, 'email' => $email] = $this->automationWithEmail(VisualAutomation::STATUS_DRAFT);
        $html = $email->message->html_content;
        Sanctum::actingAs($user, ['*']);

        $this->putJson("/api/v1/visual-automations/{$automation->id}/emails/email-1", ['subject' => 'Only the subject'])->assertOk();

        $message = $email->fresh()->message;
        $this->assertSame('Only the subject', $message->subject);
        $this->assertSame($html, $message->html_content);
    }

    public function test_update_needs_a_field_and_refuses_both_body_fields(): void
    {
        ['user' => $user, 'automation' => $automation] = $this->automationWithEmail(VisualAutomation::STATUS_DRAFT);
        Sanctum::actingAs($user, ['*']);

        $this->putJson("/api/v1/visual-automations/{$automation->id}/emails/email-1", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('fields');

        $this->putJson("/api/v1/visual-automations/{$automation->id}/emails/email-1", ['html_content' => '<p>A</p>', 'markdown_content' => 'B'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('markdown_content');
    }

    public function test_update_refuses_a_live_automation(): void
    {
        ['user' => $user, 'automation' => $automation] = $this->automationWithEmail();
        Sanctum::actingAs($user, ['*']);

        $this->putJson("/api/v1/visual-automations/{$automation->id}/emails/email-1", ['subject' => 'Changed'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.email.0', UpdateVisualAutomation::LIVE_MESSAGE);
    }

    public function test_the_emails_of_another_client_are_not_found(): void
    {
        ['automation' => $automation] = $this->automationWithEmail(VisualAutomation::STATUS_DRAFT);
        Context::forgetHidden(Tenant::CONTEXT_KEY);
        Sanctum::actingAs(User::factory()->create(), ['*']);

        $this->getJson("/api/v1/visual-automations/{$automation->id}/emails")->assertNotFound();
        $this->putJson("/api/v1/visual-automations/{$automation->id}/emails/email-1", ['subject' => 'Mine'])->assertNotFound();
    }

    public function test_a_viewer_can_read_but_cannot_write(): void
    {
        ['user' => $admin, 'automation' => $automation] = $this->automationWithEmail(VisualAutomation::STATUS_DRAFT);
        $viewer = User::factory()->create(['client_id' => $admin->client_id, 'role' => UserRole::Viewer->value]);
        Sanctum::actingAs($viewer, ['*']);

        $this->getJson("/api/v1/visual-automations/{$automation->id}/emails")->assertOk();
        $this->putJson("/api/v1/visual-automations/{$automation->id}/emails/email-1", ['subject' => 'Blocked'])->assertForbidden();
    }
}

<?php

namespace Tests\Feature\Mcp;

use App\Enums\UserRole;
use App\Mcp\Servers\ByoMailerServer;
use App\Mcp\Tools\SaveVisualAutomationEmailTool;
use App\Mcp\Tools\ViewVisualAutomationOptionsTool;
use App\Mcp\Tools\VisualAutomationDetailsTool;
use App\Mcp\Tools\VisualAutomationEmailsTool;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Models\VisualAutomationEmail;
use App\Services\VisualAutomationEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\Concerns\BuildsVisualAutomationEmails;
use Tests\TestCase;

class VisualAutomationEmailToolsTest extends TestCase
{
    use BuildsVisualAutomationEmails;
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;

    public function test_the_tools_use_the_documented_names(): void
    {
        $this->assertSame('save-visual-automation-email', app(SaveVisualAutomationEmailTool::class)->name());
        $this->assertSame('visual-automation-emails', app(VisualAutomationEmailsTool::class)->name());
    }

    public function test_save_creates_the_email_of_a_step_from_markdown(): void
    {
        ['user' => $user, 'automation' => $automation, 'email' => $existing] = $this->automationWithEmail(VisualAutomation::STATUS_DRAFT);

        ByoMailerServer::actingAs($user)->tool(SaveVisualAutomationEmailTool::class, [
            'visual_automation_id' => $automation->id,
            'node_id' => 'action-2',
            'subject' => 'Day two',
            'markdown_content' => "Hi\n\n[Unsubscribe]({{ unsubscribe_url }})",
            'email_identity_id' => $existing->message->email_identity_id,
        ])
            ->assertOk()
            ->assertSee('save the workflow with update-visual-automation');

        $email = VisualAutomationEmail::query()->where('node_id', 'action-2')->firstOrFail();
        $this->assertSame('Day two', $email->message->subject);
        $this->assertStringContainsString('href="{{ unsubscribe_url }}"', $email->message->html_content);
    }

    public function test_save_refuses_a_live_automation_and_names_the_status_tool(): void
    {
        ['user' => $user, 'automation' => $automation, 'email' => $email] = $this->automationWithEmail();
        $subject = $email->message->subject;

        ByoMailerServer::actingAs($user)->tool(SaveVisualAutomationEmailTool::class, [
            'visual_automation_id' => $automation->id,
            'node_id' => 'email-1',
            'subject' => 'Changed',
        ])
            ->assertHasErrors()
            ->assertSee('set-visual-automation-status');

        $this->assertSame($subject, $email->fresh()->message->subject);
    }

    public function test_save_hides_the_automations_of_another_account(): void
    {
        ['automation' => $automation] = $this->automationWithEmail(VisualAutomation::STATUS_DRAFT);

        ByoMailerServer::actingAs(User::factory()->create())->tool(SaveVisualAutomationEmailTool::class, [
            'visual_automation_id' => $automation->id,
            'node_id' => 'email-1',
            'subject' => 'Mine',
        ])->assertHasErrors()->assertSee('No visual automation found');
    }

    public function test_emails_lists_the_steps_with_their_numbers(): void
    {
        ['user' => $user, 'automation' => $automation, 'email' => $email, 'contact' => $contact] = $this->automationWithEmail();
        $this->fakeEmailSends();
        app(VisualAutomationEngine::class)->enroll($automation, $contact);
        app(VisualAutomationEngine::class)->processAllPending();

        ByoMailerServer::actingAs($user)->tool(VisualAutomationEmailsTool::class, ['visual_automation_id' => $automation->id])
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json
                ->where('visual_automation_id', $automation->id)
                ->where('steps.0.node_id', 'email-1')
                ->where('steps.0.step', 2)
                ->where('steps.0.email_id', $email->id)
                ->where('steps.0.stats.sent', 1)
                ->where('emails.0.id', $email->id)
                ->where('emails.0.subject', $email->message->subject)
                ->etc());
    }

    public function test_details_and_options_describe_the_send_email_step(): void
    {
        ['user' => $user, 'automation' => $automation, 'email' => $email] = $this->automationWithEmail(VisualAutomation::STATUS_DRAFT);

        ByoMailerServer::actingAs($user)->tool(VisualAutomationDetailsTool::class, ['visual_automation_id' => $automation->id])
            ->assertOk()
            ->assertSee('(#'.$email->id.') to the contact');

        ByoMailerServer::actingAs($user)->tool(ViewVisualAutomationOptionsTool::class, [])
            ->assertOk()
            ->assertSee(['send_email', 'save-visual-automation-email']);
    }

    public function test_a_viewer_can_read_but_cannot_write(): void
    {
        ['user' => $admin, 'automation' => $automation] = $this->automationWithEmail(VisualAutomation::STATUS_DRAFT);
        $viewer = User::factory()->create(['client_id' => $admin->client_id, 'role' => UserRole::Viewer->value]);

        ByoMailerServer::actingAs($viewer)->tool(VisualAutomationEmailsTool::class, ['visual_automation_id' => $automation->id])->assertOk();
        ByoMailerServer::actingAs($viewer)->tool(SaveVisualAutomationEmailTool::class, [
            'visual_automation_id' => $automation->id,
            'node_id' => 'email-1',
            'subject' => 'Blocked',
        ])->assertHasErrors();
    }

    public function test_save_refuses_broken_liquid(): void
    {
        ['user' => $user, 'automation' => $automation, 'email' => $email] = $this->automationWithEmail(VisualAutomation::STATUS_DRAFT);
        $html = $email->message->html_content;

        ByoMailerServer::actingAs($user)->tool(SaveVisualAutomationEmailTool::class, [
            'visual_automation_id' => $automation->id,
            'node_id' => 'email-1',
            'html_content' => '<p>{% if name %}x</p>',
        ])->assertHasErrors()->assertSee('No change was saved.');

        $this->assertSame($html, $email->fresh()->message->html_content);
    }
}

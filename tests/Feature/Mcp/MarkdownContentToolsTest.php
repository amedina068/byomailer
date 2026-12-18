<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Servers\ByoMailerServer;
use App\Mcp\Tools\CreateNewsletterTool;
use App\Mcp\Tools\CreateSequenceStepTool;
use App\Mcp\Tools\UpdateNewsletterTool;
use App\Mcp\Tools\UpdateSequenceStepTool;
use App\Models\EmailIdentity;
use App\Models\EmailTemplate;
use App\Models\Newsletter;
use App\Models\Sequence;
use App\Models\SequenceStep;
use App\Models\User;
use App\Support\EmailMarkdown;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MarkdownContentToolsTest extends TestCase
{
    use RefreshDatabase;

    private const MARKDOWN = "## Hi {{ first_name }}\n\n- Unlimited is **\$70** for the year\n  - or \$37/year, keep \\1 and \${1}\n\n[Unsubscribe]({{ unsubscribe_url }})";

    private const PROHIBITS = 'The markdown content field prohibits html content from being present.';

    public function test_create_newsletter_converts_markdown_to_the_html_body(): void
    {
        $user = User::factory()->create();

        ByoMailerServer::actingAs($user)->tool(CreateNewsletterTool::class, [
            'title' => 'Markdown draft',
            'markdown_content' => self::MARKDOWN,
        ])->assertOk();

        $message = Newsletter::query()->where('title', 'Markdown draft')->firstOrFail()->message;

        $this->assertSame(EmailMarkdown::toHtml(self::MARKDOWN), $message->html_content);
        $this->assertStringContainsString('<a href="{{ unsubscribe_url }}" style="color: #2563eb; text-decoration: underline">Unsubscribe</a>', $message->html_content);
        $this->assertStringContainsString('Unlimited is <strong>$70</strong> for the year', $message->html_content);
        $this->assertStringContainsString('or $37/year, keep \1 and ${1}', $message->html_content);
        $this->assertStringContainsString('$70', $message->text_content);
    }

    public function test_create_newsletter_refuses_markdown_and_html_together(): void
    {
        $user = User::factory()->create();

        ByoMailerServer::actingAs($user)->tool(CreateNewsletterTool::class, [
            'title' => 'Both',
            'html_content' => '<p>HTML</p>',
            'markdown_content' => 'Markdown',
        ])->assertHasErrors([self::PROHIBITS]);

        $this->assertDatabaseMissing('newsletters', ['title' => 'Both']);
    }

    public function test_update_newsletter_converts_markdown_to_the_html_body(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $newsletter = Newsletter::factory()->for($user)->create();

        ByoMailerServer::actingAs($user)->tool(UpdateNewsletterTool::class, [
            'newsletter_id' => $newsletter->id,
            'markdown_content' => self::MARKDOWN,
        ])->assertOk();

        $this->assertSame(EmailMarkdown::toHtml(self::MARKDOWN), $newsletter->refresh()->message->html_content);
    }

    public function test_update_newsletter_refuses_markdown_and_html_together(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $newsletter = Newsletter::factory()->for($user)->create();
        $before = $newsletter->message->html_content;

        ByoMailerServer::actingAs($user)->tool(UpdateNewsletterTool::class, [
            'newsletter_id' => $newsletter->id,
            'html_content' => '<p>HTML</p>',
            'markdown_content' => 'Markdown',
        ])->assertHasErrors([self::PROHIBITS]);

        $this->assertSame($before, $newsletter->refresh()->message->html_content);
    }

    public function test_create_sequence_step_puts_the_converted_markdown_into_the_default_template(): void
    {
        $user = User::factory()->create();
        $sequence = Sequence::factory()->for($user)->create();
        $identity = EmailIdentity::factory()->for($user)->create();
        EmailTemplate::factory()->for($user->client)->default()->create([
            'html_content' => '<header>H</header><p>{{ content }}</p>',
        ]);

        ByoMailerServer::actingAs($user)->tool(CreateSequenceStepTool::class, [
            'sequence_id' => $sequence->id,
            'delay_type' => 'days',
            'delay_days' => 1,
            'email_identity_id' => $identity->id,
            'markdown_content' => self::MARKDOWN,
        ])->assertOk();

        $html = EmailMarkdown::toHtml(self::MARKDOWN);
        $message = SequenceStep::query()->where('sequence_id', $sequence->id)->firstOrFail()->message;

        $this->assertSame($html, $message->template_slot_content);
        $this->assertSame('<header>H</header><p><div data-slot="content">'.$html.'</div></p>', $message->html_content);
        $this->assertStringContainsString('$70', $message->text_content);
    }

    public function test_create_sequence_step_refuses_markdown_and_html_together(): void
    {
        $user = User::factory()->create();
        $sequence = Sequence::factory()->for($user)->create();
        $identity = EmailIdentity::factory()->for($user)->create();

        ByoMailerServer::actingAs($user)->tool(CreateSequenceStepTool::class, [
            'sequence_id' => $sequence->id,
            'delay_type' => 'days',
            'delay_days' => 1,
            'email_identity_id' => $identity->id,
            'html_content' => '<p>HTML</p>',
            'markdown_content' => 'Markdown',
        ])->assertHasErrors([self::PROHIBITS]);

        $this->assertSame(0, SequenceStep::query()->where('sequence_id', $sequence->id)->count());
    }

    public function test_update_sequence_step_puts_the_converted_markdown_into_its_template(): void
    {
        $user = User::factory()->create();
        $sequence = Sequence::factory()->for($user)->create();
        $template = EmailTemplate::factory()->for($user)->create([
            'html_content' => '<header>H</header><p>{{ content }}</p>',
        ]);
        $step = SequenceStep::factory()->for($sequence)->create(['status' => 'draft']);

        ByoMailerServer::actingAs($user)->tool(UpdateSequenceStepTool::class, [
            'sequence_step_id' => $step->id,
            'email_template_id' => $template->id,
            'markdown_content' => self::MARKDOWN,
        ])->assertOk();

        $html = EmailMarkdown::toHtml(self::MARKDOWN);
        $message = $step->refresh()->message;

        $this->assertSame('<header>H</header><p><div data-slot="content">'.$html.'</div></p>', $message->html_content);
        $this->assertSame($html, $message->template_slot_content);
        $this->assertStringContainsString('$37/year', $message->text_content);
    }

    public function test_update_sequence_step_refuses_markdown_and_html_together(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $sequence = Sequence::factory()->for($user)->create();
        $step = SequenceStep::factory()->for($sequence)->create(['status' => 'draft']);
        $before = $step->message->html_content;

        ByoMailerServer::actingAs($user)->tool(UpdateSequenceStepTool::class, [
            'sequence_step_id' => $step->id,
            'html_content' => '<p>HTML</p>',
            'markdown_content' => 'Markdown',
        ])->assertHasErrors([self::PROHIBITS]);

        $this->assertSame($before, $step->refresh()->message->html_content);
    }

    public function test_tools_list_publishes_markdown_content_on_the_content_tools(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
            'params' => ['per_page' => 100],
        ])->assertOk();

        $tools = collect($response->json('result.tools'))->keyBy('name');

        foreach (['create-newsletter-tool', 'update-newsletter-tool', 'create-sequence-step-tool', 'update-sequence-step-tool'] as $name) {
            $property = $tools[$name]['inputSchema']['properties']['markdown_content'] ?? null;

            $this->assertIsArray($property, "{$name} does not publish markdown_content");
            $this->assertSame('string', $property['type']);
            $this->assertStringContainsString('Markdown', $property['description']);
            $this->assertNotContains('markdown_content', $tools[$name]['inputSchema']['required'] ?? []);
        }
    }
}

<?php

namespace Tests\Feature\Api;

use App\Jobs\DispatchNewsletterBatchJob;
use App\Models\EmailIdentity;
use App\Models\EmailTemplate;
use App\Models\Newsletter;
use App\Models\User;
use App\Support\EmailMarkdown;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NewsletterMarkdownApiTest extends TestCase
{
    use RefreshDatabase;

    private const MARKDOWN = "# Hello {{ first_name }}\n\nSave **\$70** today, or \$37/year. Keep \\1.\n\n[Unsubscribe]({{ unsubscribe_url }})";

    public function test_a_newsletter_can_be_created_from_markdown(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user, ['*']);

        $response = $this->postJson('/api/v1/newsletters', [
            'title' => 'Markdown',
            'subject' => 'Hi',
            'markdown_content' => self::MARKDOWN,
        ]);

        $html = EmailMarkdown::toHtml(self::MARKDOWN);

        $response->assertCreated()->assertJsonPath('data.html_content', $html);

        $message = Newsletter::query()->findOrFail($response->json('data.id'))->message;

        $this->assertSame($html, $message->html_content);
        $this->assertStringContainsString('<h1 style="font-family: Georgia', $message->html_content);
        $this->assertStringContainsString('<strong>$70</strong> today, or $37/year. Keep \1.', $message->html_content);
        $this->assertStringContainsString('<a href="{{ unsubscribe_url }}" style="color: #2563eb; text-decoration: underline">Unsubscribe</a>', $message->html_content);
        $this->assertStringContainsString('$70', $message->text_content);
        $this->assertSame('', $message->markdown_content);
    }

    public function test_html_content_is_stored_without_the_element_defaults(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/v1/newsletters', ['html_content' => '<p>Plain</p>'])
            ->assertCreated()
            ->assertJsonPath('data.html_content', '<p>Plain</p>');
    }

    public function test_a_live_newsletter_can_use_markdown_as_its_body(): void
    {
        Bus::fake([DispatchNewsletterBatchJob::class]);

        $user = User::factory()->create();
        Sanctum::actingAs($user, ['*']);
        $identity = EmailIdentity::factory()->for($user)->create();

        $this->postJson('/api/v1/newsletters', [
            'subject' => 'Going live',
            'markdown_content' => self::MARKDOWN,
            'status' => 'live',
            'scheduled_at' => now()->toDateTimeString(),
            'email_identity_id' => $identity->id,
        ])->assertCreated()->assertJsonPath('data.status', 'queued');

        Bus::assertDispatched(DispatchNewsletterBatchJob::class);
    }

    public function test_a_live_newsletter_still_needs_a_body(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user, ['*']);
        $identity = EmailIdentity::factory()->for($user)->create();

        $this->postJson('/api/v1/newsletters', [
            'subject' => 'Going live',
            'status' => 'live',
            'scheduled_at' => now()->toDateTimeString(),
            'email_identity_id' => $identity->id,
        ])->assertUnprocessable()->assertJsonValidationErrors(['html_content' => 'The html content field is required.']);
    }

    public function test_a_request_cannot_send_markdown_and_html_together(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/v1/newsletters', [
            'html_content' => '<p>HTML</p>',
            'markdown_content' => 'Markdown',
        ])->assertUnprocessable()->assertJsonValidationErrors([
            'markdown_content' => 'The markdown content field prohibits html content from being present.',
        ]);

        $this->assertSame(0, Newsletter::query()->count());
    }

    public function test_markdown_with_unsafe_html_is_refused(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/v1/newsletters', [
            'markdown_content' => "Hi\n\n<form></form>",
        ])->assertUnprocessable()->assertJsonValidationErrors([
            'markdown_content' => 'The markdown content contains unsafe HTML. The <form> tag is not allowed.',
        ]);
    }

    public function test_markdown_has_the_same_size_cap_as_html(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/v1/newsletters', [
            'markdown_content' => str_repeat('a', 524289),
        ])->assertUnprocessable()->assertJsonValidationErrors([
            'markdown_content' => 'The markdown content field must not be greater than 524288 characters.',
        ]);
    }

    public function test_markdown_goes_into_the_template_slot(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user, ['*']);
        $template = EmailTemplate::factory()->for($user->client)->create([
            'html_content' => '<header>H</header>{{ content }}<footer>F</footer>',
        ]);

        $response = $this->postJson('/api/v1/newsletters', [
            'email_template_id' => $template->id,
            'markdown_content' => self::MARKDOWN,
        ])->assertCreated();

        $html = EmailMarkdown::toHtml(self::MARKDOWN);
        $message = Newsletter::query()->findOrFail($response->json('data.id'))->message;

        $this->assertSame($html, $message->template_slot_content);
        $this->assertSame('<header>H</header><div data-slot="content">'.$html.'</div><footer>F</footer>', $message->composedHtml());
    }

    public function test_an_update_can_replace_the_body_of_both_variants_with_markdown(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user, ['*']);
        $newsletter = Newsletter::factory()->for($user)->create();

        $this->patchJson("/api/v1/newsletters/{$newsletter->id}", [
            'ab_test_enabled' => true,
            'subject_b' => 'B',
            'markdown_content' => 'Variant **A**',
            'markdown_content_b' => 'Variant **B**',
        ])->assertOk()
            ->assertJsonPath('data.html_content', EmailMarkdown::toHtml('Variant **A**'))
            ->assertJsonPath('data.html_content_b', EmailMarkdown::toHtml('Variant **B**'));
    }

    public function test_an_ab_test_accepts_markdown_for_variant_b_on_create(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/v1/newsletters', [
            'subject' => 'A',
            'html_content' => '<p>A</p>',
            'ab_test_enabled' => true,
            'subject_b' => 'B',
            'markdown_content_b' => 'Variant B',
        ])->assertCreated()->assertJsonPath('data.html_content_b', EmailMarkdown::toHtml('Variant B'));
    }

    public function test_an_update_with_only_markdown_is_a_valid_update(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user, ['*']);
        $newsletter = Newsletter::factory()->for($user)->create();

        $this->patchJson("/api/v1/newsletters/{$newsletter->id}", ['markdown_content' => 'New body'])
            ->assertOk()
            ->assertJsonPath('data.html_content', EmailMarkdown::toHtml('New body'));
    }
}

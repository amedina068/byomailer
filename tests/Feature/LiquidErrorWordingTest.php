<?php

namespace Tests\Feature;

use App\Mcp\Servers\ByoMailerServer;
use App\Mcp\Tools\UpdateNewsletterTool;
use App\Models\Newsletter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * QA-non-technical-3: a Liquid error names the part of the email in plain
 * words and the tag that is wrong. The dashboard leaves out the line
 * number, because its visual editor has no lines. The API and MCP keep it.
 */
class LiquidErrorWordingTest extends TestCase
{
    use RefreshDatabase;

    private const CONTENT = "<p>Hi</p>\n<p>{% if plan == \"pro\" %}Pro tip</p>";

    private const PROBLEM = 'A {% if %} tag has no closing {% endif %} tag.';

    public function test_the_dashboard_content_step_names_the_tag_and_leaves_out_the_line(): void
    {
        [$user, $newsletter] = $this->draft();

        $this->actingAs($user)->withHeader('X-Inertia', 'true')
            ->patch(route('newsletters.content.update', $newsletter), [
                'title' => 'News', 'subject' => '{% if vip %}Hi', 'html_content' => self::CONTENT,
            ])
            ->assertInvalid([
                'subject' => 'The subject is not valid Liquid. '.self::PROBLEM,
                'html_content' => 'The email content is not valid Liquid. '.self::PROBLEM,
            ]);
    }

    public function test_the_dashboard_include_refusal_names_the_content(): void
    {
        [$user, $newsletter] = $this->draft();

        $this->actingAs($user)->withHeader('X-Inertia', 'true')
            ->patch(route('newsletters.content.update', $newsletter), [
                'title' => 'News', 'subject' => 'Hi', 'html_content' => "<p>{% include 'footer' %}</p>",
            ])
            ->assertInvalid(['html_content' => 'The email content is not valid Liquid. The {% include %} tag is not available in email content.']);
    }

    public function test_the_api_keeps_the_line_number(): void
    {
        [$user, $newsletter] = $this->draft();
        Sanctum::actingAs($user, ['*']);

        $this->patchJson("/api/v1/newsletters/{$newsletter->id}", ['html_content' => self::CONTENT])
            ->assertJsonValidationErrors(['html_content' => 'The email content is not valid Liquid on line 2. '.self::PROBLEM]);
    }

    public function test_mcp_keeps_the_line_number(): void
    {
        [$user, $newsletter] = $this->draft();

        ByoMailerServer::actingAs($user)
            ->tool(UpdateNewsletterTool::class, ['newsletter_id' => $newsletter->id, 'html_content' => self::CONTENT])
            ->assertHasErrors(['The email content is not valid Liquid on line 2. '.self::PROBLEM]);
    }

    /**
     * @return array{User, Newsletter}
     */
    private function draft(): array
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        return [$user, Newsletter::factory()->for($user)->create(['status' => 'draft'])];
    }
}

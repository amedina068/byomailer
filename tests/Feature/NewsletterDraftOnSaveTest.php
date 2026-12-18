<?php

namespace Tests\Feature;

use App\Enums\NewsletterStatus;
use App\Enums\UserRole;
use App\Models\EmailTemplate;
use App\Models\Message;
use App\Models\Newsletter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * "New newsletter" opens an empty content step. The draft and its message
 * exist only after the first save (QA B-050).
 */
class NewsletterDraftOnSaveTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_newsletter_opens_the_content_step_and_creates_no_row(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('newsletters.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('newsletters/Create')
                ->where('draftNewsletter', null)
                ->where('initialStep', 'content')
                ->where('defaultTitle', Newsletter::DEFAULT_TITLE));

        $this->assertSame(0, Newsletter::withoutGlobalScopes()->count());
        $this->assertSame(0, Message::withoutGlobalScopes()->count());
    }

    public function test_a_reload_of_the_new_newsletter_page_creates_no_row(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('newsletters.create'))->assertOk();
        $this->actingAs($user)->get(route('newsletters.create'))->assertOk();

        $this->assertSame(0, Newsletter::withoutGlobalScopes()->count());
        $this->actingAs($user)->get(route('newsletters.index'))
            ->assertInertia(fn (Assert $page) => $page->has('newsletters', 0));
    }

    public function test_the_first_save_creates_one_draft_with_its_message_and_opens_its_content_step(): void
    {
        $user = User::factory()->create();
        User::factory()->create();

        $response = $this->actingAs($user)->post(route('newsletters.store'), [
            'title' => 'April update',
            'subject' => 'Hello {{ name }}',
            'preview_text' => 'News',
            'html_content' => '<p>Hi there</p>',
        ]);

        $newsletter = Newsletter::withoutGlobalScopes()->sole();
        $response->assertRedirect(route('newsletters.content.show', $newsletter));

        $this->assertSame($user->client_id, $newsletter->client_id);
        $this->assertSame($user->id, $newsletter->user_id);
        $this->assertSame(NewsletterStatus::Draft, $newsletter->status);
        $this->assertSame('April update', $newsletter->title);

        $message = Message::withoutGlobalScopes()->sole();
        $this->assertTrue($message->messageable()->withoutGlobalScopes()->first()->is($newsletter));
        $this->assertSame($user->client_id, $message->client_id);
        $this->assertSame('Hello {{ name }}', $message->subject);
        $this->assertSame('News', $message->preview_text);
        $this->assertSame('<p>Hi there</p>', $message->html_content);
        $this->assertSame('Hi there', trim($message->text_content));
    }

    public function test_the_first_save_with_a_template_keeps_the_slot_content(): void
    {
        $user = User::factory()->create();
        $template = EmailTemplate::factory()->for($user)->default()->create();

        $this->actingAs($user)->post(route('newsletters.store'), [
            'title' => 'With template',
            'subject' => 'Hello',
            'html_content' => '<div data-slot="content"><p>Inside</p></div>',
            'email_template_id' => $template->id,
        ])->assertSessionHasNoErrors();

        $message = Message::withoutGlobalScopes()->sole();
        $this->assertSame($template->id, $message->email_template_id);
        $this->assertSame('<p>Inside</p>', $message->template_slot_content);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidFirstSaves(): array
    {
        return [
            'no title' => [['title' => '', 'subject' => 'Hi', 'html_content' => '<p>Hi</p>'], 'title'],
            'no subject' => [['title' => 'T', 'subject' => '', 'html_content' => '<p>Hi</p>'], 'subject'],
            'no body' => [['title' => 'T', 'subject' => 'Hi', 'html_content' => ''], 'html_content'],
            'broken Liquid tag' => [['title' => 'T', 'subject' => 'Hi', 'html_content' => '<p>{% if %}</p>'], 'html_content'],
            'template of another client' => [['title' => 'T', 'subject' => 'Hi', 'html_content' => '<p>Hi</p>', 'email_template_id' => 'other'], 'email_template_id'],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('invalidFirstSaves')]
    public function test_a_first_save_with_errors_creates_nothing(array $payload, string $field): void
    {
        $user = User::factory()->create();

        if (($payload['email_template_id'] ?? null) === 'other') {
            $payload['email_template_id'] = EmailTemplate::factory()->create()->id;
        }

        $this->actingAs($user)
            ->from(route('newsletters.create'))
            ->post(route('newsletters.store'), $payload)
            ->assertRedirect(route('newsletters.create'))
            ->assertSessionHasErrors($field);

        $this->assertSame(0, Newsletter::withoutGlobalScopes()->count());
        $this->assertSame(0, Message::withoutGlobalScopes()->count());
    }

    public function test_another_client_cannot_open_or_change_the_new_draft(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();

        $this->actingAs($owner)->post(route('newsletters.store'), [
            'title' => 'Private',
            'subject' => 'Hi',
            'html_content' => '<p>Hi</p>',
        ]);
        $newsletter = Newsletter::withoutGlobalScopes()->sole();

        $this->actingAs($stranger)->get(route('newsletters.content.show', $newsletter))->assertNotFound();
        $this->actingAs($stranger)->patch(route('newsletters.content.update', $newsletter), [
            'title' => 'Taken',
            'subject' => 'Hi',
            'html_content' => '<p>Hi</p>',
        ])->assertNotFound();
        $this->actingAs($stranger)->get(route('newsletters.index'))
            ->assertInertia(fn (Assert $page) => $page->has('newsletters', 0));

        $this->assertSame('Private', Newsletter::withoutGlobalScopes()->sole()->title);
    }

    public function test_a_viewer_can_open_the_page_but_cannot_create_a_draft(): void
    {
        $admin = User::factory()->create();
        $viewer = User::factory()->create(['client_id' => $admin->client_id, 'role' => UserRole::Viewer->value]);

        $this->actingAs($viewer)->get(route('newsletters.create'))->assertOk();
        $this->actingAs($viewer)->post(route('newsletters.store'), [
            'title' => 'Blocked',
            'subject' => 'Hi',
            'html_content' => '<p>Hi</p>',
        ])->assertForbidden();

        $this->assertSame(0, Newsletter::withoutGlobalScopes()->count());
    }

    public function test_a_save_of_a_saved_draft_still_updates_that_draft(): void
    {
        $user = User::factory()->create();
        $newsletter = Newsletter::factory()->for($user)->create(['status' => NewsletterStatus::Draft]);

        $this->actingAs($user)->patch(route('newsletters.content.update', $newsletter), [
            'title' => 'Second save',
            'subject' => 'Hi',
            'html_content' => '<p>Hi</p>',
        ])->assertRedirect(route('newsletters.variables.show', $newsletter));

        $this->assertSame(1, Newsletter::withoutGlobalScopes()->count());
        $this->assertSame('Second save', $newsletter->fresh()->title);
    }
}

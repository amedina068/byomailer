<?php

namespace Tests\Feature;

use App\Enums\AbVariant;
use App\Enums\SequenceStatus;
use App\Mcp\Servers\ByoMailerServer;
use App\Mcp\Tools\CreateEmailTemplateTool;
use App\Mcp\Tools\CreateNewsletterTool;
use App\Mcp\Tools\CreateSequenceStepTool;
use App\Mcp\Tools\UpdateEmailTemplateTool;
use App\Mcp\Tools\UpdateListTool;
use App\Mcp\Tools\UpdateNewsletterTool;
use App\Mcp\Tools\UpdateSequenceStepTool;
use App\Models\Block;
use App\Models\EmailIdentity;
use App\Models\EmailTemplate;
use App\Models\MailList;
use App\Models\Newsletter;
use App\Models\Sequence;
use App\Models\SequenceStep;
use App\Models\User;
use App\Support\EmailMarkdown;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Mcp\Server\Testing\TestResponse as ToolResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * R1: each draft from before Liquid stays savable on each save path. Only a
 * newly typed `{%` tag that is not valid Liquid is refused.
 */
class LegacyDraftSaveTest extends TestCase
{
    use RefreshDatabase;

    private const A = ['subject', 'preview_text', 'html_content'];

    private const B = ['subject_b', 'preview_text_b', 'html_content_b'];

    private const PATHS = [
        'dashboard newsletter' => self::A,
        'dashboard newsletter variant B' => self::B,
        'api create newsletter' => [...self::A, 'markdown_content'],
        'api create newsletter variant B' => [...self::B, 'markdown_content_b'],
        'api update newsletter' => [...self::A, 'markdown_content'],
        'api update newsletter variant B' => [...self::B, 'markdown_content_b'],
        'mcp create-newsletter-tool' => [...self::A, 'markdown_content'],
        'mcp update-newsletter-tool' => [...self::A, 'markdown_content'],
        'dashboard sequence step' => ['subject', 'preview_text', 'content'],
        'mcp create-sequence-step-tool' => [...self::A, 'markdown_content'],
        'mcp update-sequence-step-tool' => [...self::A, 'markdown_content'],
        'dashboard create block' => ['html_content'],
        'dashboard update block' => ['html_content'],
        'api create block' => ['html_content'],
        'api update block' => ['html_content'],
        'dashboard create email template' => ['html_content'],
        'dashboard update email template' => ['html_content'],
        'mcp create-email-template-tool' => ['html_content'],
        'mcp update-email-template-tool' => ['html_content'],
        'dashboard list opt-in' => ['opt_in_subject', 'opt_in_html_content'],
        'mcp update-list' => ['opt_in_subject', 'opt_in_html_content'],
    ];

    private const TEMPLATE = '<a href="{{ unsubscribe_url }}">Unsubscribe</a>{{ content }}';

    private const UNCLOSED_IF = 'A {% if %} tag has no closing {% endif %} tag.';

    /**
     * @return array<string, array{string, string}>
     */
    public static function fields(): array
    {
        return collect(self::PATHS)->flatMap(fn (array $fields, string $path): array => collect($fields)
            ->mapWithKeys(fn (string $field): array => ["{$path}: {$field}" => [$path, $field]])->all())->all();
    }

    #[DataProvider('fields')]
    public function test_old_drafts_save_and_a_new_broken_tag_is_refused(string $path, string $field): void
    {
        $user = User::factory()->create();
        $creates = str_contains($path, 'create');
        $broken = $this->value($path, '{% if a %}x');
        $part = match (true) {
            str_contains($field, 'subject') => 'subject',
            str_contains($field, 'preview_text') => 'preview text',
            default => 'email content',
        };
        // The dashboard editors have no line numbers. The API and MCP keep the line.
        $line = str_contains($field, 'content') && ! str_starts_with($path, 'dashboard');
        $message = "The {$part} is not valid Liquid".($line ? ' on line 1. ' : '. ').self::UNCLOSED_IF;

        // Checks 1 and 2: an old draft saves unchanged, and with an edit of other fields and of the text around its tags.
        foreach ($creates ? ['Hi {{ first name }}'] : ['Hi {{ first name }}', '50{% off %} today'] as $old) {
            $value = $this->value($path, $old);
            $record = $creates ? null : $this->store($path, $user, $field, $value);
            $this->assertSaved($this->send($path, $user, $record, [$field => $value]));
            $this->assertSaved($this->send($path, $user, $record, [$field => $value.' now'], edited: true));
        }

        // Check 3: a newly typed broken tag is refused with a message that names the field.
        $record = $creates ? null : $this->store($path, $user, $field, $this->value($path, 'Hi'));
        $this->assertRefused($this->send($path, $user, $record, [$field => $broken]), $field, $message);

        // Check 4: only the stored tags of the record of the client pass. A create has no stored value.
        $record = $this->store($path, $user, $field, $broken);
        $identical = $this->send($path, $user, $creates ? null : $record, [$field => $broken]);
        $creates ? $this->assertRefused($identical, $field, $message) : $this->assertSaved($identical);
        $this->assertRefused($this->send($path, $user, $creates ? null : $record, [$field => str_replace('if a', 'if b', $broken)]), $field, $message);

        if (! $creates) {
            $foreign = $this->store($path, User::factory()->create(), $field, $broken);
            $this->assertRefused(
                $this->send($path, $user, $foreign, [$field => $broken]),
                $field,
                $path === 'mcp update-list' ? "No list found with id {$foreign->getKey()}." : $message,
            );
        }
    }

    public function test_variant_a_keeps_its_old_draft_when_variant_b_has_the_lower_id(): void
    {
        $user = User::factory()->create();
        $old = '<p>Use {% off %} today</p>';
        $newsletter = Tenant::run($user->client_id, function () use ($user, $old): Newsletter {
            $newsletter = Newsletter::factory()->for($user)->create();
            $newsletter->message->update(['variant' => AbVariant::B, 'html_content' => '<p>B</p>']);
            $newsletter->message->replicate()->fill(['variant' => AbVariant::A, 'html_content' => $old])->save();

            return $newsletter;
        });

        $this->actingAs($user)->patch(route('newsletters.content.update', $newsletter), [
            'title' => 'News', 'subject' => 'Hi', 'html_content' => $old,
            'ab_test_enabled' => true, 'subject_b' => 'Hi', 'html_content_b' => '<p>B</p>',
        ])->assertValid();
    }

    public function test_markdown_tags_stay_in_the_template_slot_after_the_save(): void
    {
        $user = User::factory()->create();
        $markdown = "{% if a %}\n\nHi\n\n{% endif %}";
        [$sequence, $identity] = Tenant::run($user->client_id, fn (): array => [
            Sequence::factory()->for($user)->create(),
            EmailIdentity::factory()->for($user)->create(),
            EmailTemplate::factory()->for($user)->default()->create(),
        ]);

        ByoMailerServer::actingAs($user)->tool(CreateSequenceStepTool::class, [
            'sequence_id' => $sequence->id, 'delay_type' => 'days', 'delay_days' => 1,
            'email_identity_id' => $identity->id, 'markdown_content' => $markdown,
        ])->assertHasNoErrors();

        $slot = Tenant::run($user->client_id, fn (): ?string => SequenceStep::query()->sole()->message->template_slot_content);
        $this->assertSame(EmailMarkdown::toHtml($markdown), $slot);
        $this->assertStringStartsWith('{% if a %}', (string) $slot);
    }

    private function value(string $path, string $text): string
    {
        return str_contains($path, 'template') ? self::TEMPLATE.$text : $text;
    }

    /**
     * Save a record of the path with the value in the column of the field.
     */
    private function store(string $path, User $user, string $field, string $value): Model
    {
        $column = preg_replace(['/^opt_in_/', '/^markdown_/', '/_b$/', '/^content$/'], ['', '', '', 'html_content'], $field);

        return Tenant::run($user->client_id, function () use ($path, $user, $column, $value): Model {
            if (str_contains($path, 'newsletter')) {
                $newsletter = Newsletter::factory()->for($user)->withAbTest()->create();
                (str_contains($path, 'variant B') ? $newsletter->messageB : $newsletter->messageA)->update([$column => $value]);

                return $newsletter;
            }

            if (str_contains($path, 'step')) {
                $step = SequenceStep::factory()->for(Sequence::factory()->for($user))->create(['status' => SequenceStatus::Draft]);
                $step->message->update([$column => $value]);

                return $step;
            }

            if (str_contains($path, 'list')) {
                $list = MailList::factory()->for($user)->create(['opt_in_enabled' => true]);
                $identity = EmailIdentity::factory()->for($user)->create();
                $list->message()->create([
                    'user_id' => $user->id, 'email_identity_id' => $identity->id, 'from_email' => $identity->email,
                    'subject' => 'Confirm', 'html_content' => '<p>Confirm</p>', 'text_content' => 'Confirm', 'markdown_content' => '',
                    $column => $value,
                ]);

                return $list;
            }

            return (str_contains($path, 'block') ? Block::factory() : EmailTemplate::factory())
                ->for($user)->create([$column => $value]);
        });
    }

    /**
     * @param  array<string, string>  $fields
     */
    private function send(string $path, User $user, ?Model $record, array $fields, bool $edited = false): TestResponse|ToolResponse
    {
        $id = $record?->getKey();
        $name = 'n'.($id ?? 'new').($edited ? '_edited' : '');
        $identity = Tenant::run($user->client_id, fn (): int => EmailIdentity::query()->value('id') ?? EmailIdentity::factory()->for($user)->create()->id);
        $markdownOf = array_flip(array_intersect_key(EmailMarkdown::FIELDS, $fields));
        $newsletter = array_diff_key(['title' => $name, 'subject' => 'Hi', 'html_content' => '<p>Hi</p>', ...$fields], $markdownOf);
        $newsletterB = array_diff_key(['ab_test_enabled' => true, 'subject_b' => 'Hi', 'html_content_b' => '<p>Hi</p>'], $markdownOf);
        $step = ['delay_type' => 'days', 'delay_days' => $edited ? 2 : 1, 'email_identity_id' => $identity, ...$fields];
        $named = ['name' => $name, ...$fields];
        $mcp = ByoMailerServer::actingAs($user);
        $web = $this->actingAs($user);

        // The dashboard sends each save as an Inertia request.
        if (str_starts_with($path, 'dashboard')) {
            $web->withHeader('X-Inertia', 'true');
        }

        if (str_starts_with($path, 'api')) {
            Sanctum::actingAs($user, ['*']);
        }

        return match ($path) {
            'dashboard newsletter', 'dashboard newsletter variant B' => $web->patch(route('newsletters.content.update', $id), [...$newsletterB, ...$newsletter]),
            'api create newsletter', 'api create newsletter variant B' => $this->postJson('/api/v1/newsletters', [...$newsletterB, ...$newsletter, 'status' => 'draft']),
            'api update newsletter', 'api update newsletter variant B' => $this->patchJson("/api/v1/newsletters/{$id}", ['title' => $name, ...$fields]),
            'mcp create-newsletter-tool' => $mcp->tool(CreateNewsletterTool::class, $newsletter),
            'mcp update-newsletter-tool' => $mcp->tool(UpdateNewsletterTool::class, ['newsletter_id' => $id, 'title' => $name, ...$fields]),
            'dashboard sequence step' => $web->patch(route('sequences.steps.update', ['sequence' => $record?->getAttribute('sequence_id'), 'sequenceStep' => $id]), $step),
            'mcp create-sequence-step-tool' => $mcp->tool(CreateSequenceStepTool::class, ['sequence_id' => Sequence::factory()->for($user)->create()->id, ...$step]),
            'mcp update-sequence-step-tool' => $mcp->tool(UpdateSequenceStepTool::class, ['sequence_step_id' => $id, ...$step]),
            'dashboard create block' => $web->post(route('blocks.store'), $named),
            'dashboard update block' => $web->put(route('blocks.update', $id), $named),
            'api create block' => $this->postJson('/api/v1/blocks', $named),
            'api update block' => $this->patchJson("/api/v1/blocks/{$id}", $named),
            'dashboard create email template' => $web->post(route('email-templates.store'), $named),
            'dashboard update email template' => $web->put(route('email-templates.update', $id), $named),
            'mcp create-email-template-tool' => $mcp->tool(CreateEmailTemplateTool::class, $named),
            'mcp update-email-template-tool' => $mcp->tool(UpdateEmailTemplateTool::class, ['email_template_id' => $id, ...$named]),
            'dashboard list opt-in' => $web->put(route('lists.update', $id), [
                'opt_in_enabled' => true, 'opt_in_subject' => 'Confirm', 'opt_in_html_content' => '<p>Confirm</p>',
                'opt_in_email_identity_id' => $identity, ...$named,
            ]),
            'mcp update-list' => $mcp->tool(UpdateListTool::class, ['list_id' => $id, ...$named]),
        };
    }

    private function assertSaved(TestResponse|ToolResponse $response): void
    {
        if ($response instanceof ToolResponse) {
            $response->assertHasNoErrors();

            return;
        }

        $response->assertValid();
        $this->assertLessThan(400, $response->status());
    }

    private function assertRefused(TestResponse|ToolResponse $response, string $field, string $message): void
    {
        $response instanceof ToolResponse ? $response->assertHasErrors([$message]) : $response->assertInvalid([$field => $message]);
    }
}

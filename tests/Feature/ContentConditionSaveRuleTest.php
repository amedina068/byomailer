<?php

namespace Tests\Feature;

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
use App\Models\Segment;
use App\Models\Sequence;
use App\Models\SequenceStep;
use App\Models\Tag;
use App\Models\Topic;
use App\Models\User;
use App\Rules\ValidContentConditions;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Testing\TestResponse;
use Laravel\Mcp\Server\Testing\TestResponse as ToolResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The save rule of conditional sections (QA matrix C): shapes, caps,
 * references in the client, the unchanged-value pass and the save paths.
 */
class ContentConditionSaveRuleTest extends TestCase
{
    use RefreshDatabase;

    private const UNBALANCED = 'The html content has a <div> without its closing </div>.';

    private const BACKSTOP = 'Remove the text "data-bm-condition" and any svg or math element from the email body.';

    private const TEMPLATE = '<a href="{{ unsubscribe_url }}">Unsubscribe</a>{{ content }}';

    private User $user;

    /** @var array<string, int> */
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $other = User::factory()->create();
        $this->ids = Tenant::run($this->user->client_id, function () use ($other): array {
            Tag::factory()->for($this->user)->create(['name' => 'vip']);
            Tag::factory()->for($this->user)->create(['name' => 'fans <3']);
            Tag::factory()->for($this->user)->create(['name' => 'VIP Gold']);
            Tag::factory()->for($other)->create(['name' => 'foreign']);
            $topic = Topic::factory()->for($this->user)->create();
            $foreignTopic = Topic::factory()->for($other)->create();
            $deleted = MailList::factory()->for($this->user)->create();
            $deleted->delete();

            return [
                '%list%' => $topic->list_id, '%topic%' => $topic->id, '%deleted%' => $deleted->id,
                '%flist%' => $foreignTopic->list_id, '%ftopic%' => $foreignTopic->id,
                '%segment%' => Segment::factory()->create(['client_id' => $this->user->client_id])->id,
                '%archived%' => Segment::factory()->create(['client_id' => $this->user->client_id, 'archived_at' => now()])->id,
                '%fsegment%' => Segment::factory()->create(['client_id' => $other->client_id])->id,
            ];
        });
    }

    /**
     * @return array<string, array{string, ?string}>
     */
    public static function bodies(): array
    {
        $values = fn (int $count): array => array_map(fn (int $i): array => [self::attribute("v{$i}")], range(1, $count));
        $sections = fn (array $conditions): string => implode('', array_map(self::section(...), $conditions));
        $nest = fn (int $depth): string => array_reduce(range(1, $depth), fn (string $inner, int $i): string => self::section([self::attribute("d{$i}")], $inner), '<p>x</p>');
        $vip = self::section([self::filter('tags', ['vip'])]);
        $vips = fn (int $count): string => self::section([self::filter('tags', array_fill(0, $count, 'vip'))]);

        return [
            'a tag section' => [$vip, null],
            'a list, a topic and a segment' => [self::section([self::filter('lists', ['%list%'])]).self::section([self::filter('topics', ['%topic%'])]).self::section(['segment_id' => '%segment%']), null],
            'an archived segment' => [self::section(['segment_id' => '%archived%']), null],
            'an attribute that is set' => [self::section([self::filter('attributes', [['key' => 'plan', 'operator' => 'is_set']])]), null],
            'no section and an unbalanced div' => ['<div><p>old</p>', null],
            '10 conditions' => [$sections($values(10)), null],
            '11 conditions' => [$sections($values(11)), 'Section 11: an email can have at most 10 different conditions.'],
            '11 sections with one condition twice' => [$sections([...$values(10), [self::attribute('v1')]]), null],
            'depth 3' => [$nest(3), null],
            'depth 4' => [$nest(4), 'Section 4: sections can nest at most 3 levels deep.'],
            '10 filters' => [self::section(array_fill(0, 10, self::attribute('x'))), null],
            '11 filters' => [$vip.self::section(array_fill(0, 11, self::attribute('x'))), 'Section 2: a condition can have at most 10 filters.'],
            '100 values in a filter' => [$vips(100), null],
            '101 values in a filter' => [$vip.$vips(101), 'Section 2: a filter can have at most 100 values.'],
            '200 references' => [$vips(100).$vips(100), null],
            '201 references' => [$vips(100).$vips(100).$vip, 'Section 3: the conditions of an email can refer to at most 200 tags, lists, topics and segments.'],
            'a value of 4096 bytes' => [self::section([self::attribute(str_repeat('é', 2048))]), null],
            'a value of 4097 bytes' => [self::section([self::attribute(str_repeat('é', 2048).'a')]), 'Section 1: a filter value can have at most 4096 bytes.'],
            'an unknown category' => [self::section([self::filter('date', [])]), 'Section 1: the category "date" cannot be used in a condition.'],
            'a segment filter in a list' => [self::section([self::filter('segment', ['%segment%'])]), 'Section 1: use {"segment_id": n} for a segment.'],
            'output braces' => [self::section([self::attribute('{{ x }}')]), 'Section 1: a condition cannot contain {{ or {%.'],
            'a liquid tag' => [self::section([self::attribute('{% if %}')]), 'Section 1: a condition cannot contain {{ or {%.'],
            'bad JSON' => ['<div data-bm-condition="[{">x</div>', 'Section 1: the condition is not valid JSON.'],
            'an empty array' => [self::section([]), 'Section 1: the condition has no filters.'],
            'a string segment id' => [self::section(['segment_id' => '4']), 'Section 1: segment_id must be a positive whole number.'],
            'a negative segment id' => [self::section(['segment_id' => -4]), 'Section 1: segment_id must be a positive whole number.'],
            'an unquoted value' => ['<div data-bm-condition=[]>x</div>', 'Section 1: put the data-bm-condition value in quotes.'],
            'two attributes' => ['<div data-bm-condition="[]" data-bm-condition="[]">x</div>', 'Section 1: a section can have only one data-bm-condition attribute.'],
            'single quotes' => ["<div data-bm-condition='[{\"category\":\"tags\",\"mode\":\"any\",\"values\":[\"vip\"]}]'>x</div>", null],
            'numeric entity quotes' => [str_replace('&quot;', '&#34;', $vip), null],
            'an upper-case name and extra attributes' => [str_replace('data-bm-condition', 'class="a" DATA-BM-CONDITION', $vip), null],
            'a raw less-than sign' => ["<div data-bm-condition='[{\"category\":\"tags\",\"mode\":\"any\",\"values\":[\"fans <3\"]}]'>x</div>", null],
            'an encoded less-than sign' => [self::section([self::filter('tags', ['fans <3'])]), null],
            'a section in a comment' => ["<!-- {$vip} -->", self::BACKSTOP],
            'a section in a script' => ["<script>{$vip}</script>", self::BACKSTOP],
            'a section in a style' => ["<style>{$vip}</style>", self::BACKSTOP],
            'the attribute name in text' => ['<p>Use data-bm-condition</p>', self::BACKSTOP],
            'a section in an svg' => ["<svg>{$vip}</svg>", self::BACKSTOP],
            'a section after a math element' => ["<math><mi>x</mi></math>{$vip}", self::BACKSTOP],
            'an unclosed section' => ['<div data-bm-condition="[]"><p>x</p>', self::UNBALANCED],
            'an early end tag' => [$vip.'</div>', self::UNBALANCED],
            'a condition on a p' => [$vip.'<p data-bm-condition="[]">x</p>', 'Section 2: a condition must be on a div.'],
            'a condition on an end tag' => ['<div>x</div data-bm-condition="[]">', 'Section 1: a condition must be on a div.'],
            'no mode' => [self::section([['category' => 'tags', 'values' => ['vip']]]), 'Section 1: a match mode is required for this filter.'],
            'an attribute filter with no values' => [self::section([self::filter('attributes', [])]), 'Section 1: choose an attribute for this filter.'],
            'a bad attribute operator' => [self::section([self::filter('attributes', [['key' => 'plan', 'operator' => 'like', 'value' => 'a']])]), 'Section 1: the selected operator is not valid for an attribute filter.'],
            'an empty attribute value' => [self::section([self::attribute('')]), 'Section 1: enter a value for the attribute "plan".'],
            'a list id that is not a number' => [self::section([self::filter('lists', ['abc'])]), 'Section 1: choose at least one list.'],
            'a tag name in lower case' => [self::section([self::filter('tags', ['vip gold'])]), null],
            'a tag name in upper case' => [self::section([self::filter('tags', ['VIP'])]), null],
            'a missing tag' => [$vip.self::section([self::filter('tags', ['ghost'])]), 'Section 2: the tag "ghost" does not exist.'],
            'a tag of another client' => [self::section([self::filter('tags', ['foreign'])]), 'Section 1: the tag "foreign" does not exist.'],
            'a deleted list' => [self::section([self::filter('lists', ['%deleted%'])]), 'Section 1: the list %deleted% does not exist.'],
            'a list of another client' => [self::section([self::filter('lists', ['%flist%'])]), 'Section 1: the list %flist% does not exist.'],
            'a topic of another client' => [self::section([self::filter('topics', ['%ftopic%'])]), 'Section 1: the topic %ftopic% does not exist.'],
            'a segment of another client' => [self::section(['segment_id' => '%fsegment%']), 'Section 1: the segment %fsegment% does not exist.'],
        ];
    }

    #[DataProvider('bodies')]
    public function test_the_rule_pins_each_body(string $html, ?string $message): void
    {
        $this->actingAsTenant($this->user->client_id);
        $errors = Validator::make(['html_content' => strtr($html, $this->ids)], ['html_content' => [new ValidContentConditions]])->errors();

        $this->assertSame($message === null ? [] : ['html_content' => [strtr($message, $this->ids)]], $errors->toArray());
    }

    public function test_one_body_runs_at_most_four_reference_queries(): void
    {
        $this->actingAsTenant($this->user->client_id);
        $html = strtr(self::section([self::filter('tags', ['vip']), self::filter('lists', ['%list%'])])
            .self::section([self::filter('topics', ['%topic%']), self::filter('tags', ['fans <3'])])
            .self::section([self::filter('lists', ['%list%'])]).self::section(['segment_id' => '%segment%']), $this->ids);

        DB::enableQueryLog();
        $this->assertTrue(Validator::make(['b' => $html], ['b' => [new ValidContentConditions]])->passes());
        $this->assertCount(4, DB::getQueryLog());
    }

    public function test_a_deleted_tag_blocks_only_an_edit_of_its_section(): void
    {
        $this->actingAsTenant($this->user->client_id);
        $list = self::section([self::filter('lists', ['%list%'])]);
        $stored = strtr(self::section([self::filter('tags', ['vip'])]).$list, $this->ids);
        Tag::query()->where('name', 'vip')->delete();
        $validate = fn (string $html): array => Validator::make(['html_content' => $html], ['html_content' => [new ValidContentConditions($stored)]])->errors()->toArray();

        $this->assertSame([], $validate('<p>New intro</p>'.$stored));
        $this->assertSame([], $validate(str_replace(strtr($list, $this->ids), strtr(self::section([self::filter('topics', ['%topic%'])]), $this->ids), $stored)));
        $this->assertSame(['html_content' => ['Section 1: the tag "vip" does not exist.']], $validate(str_replace('any', 'all', $stored)));
    }

    /**
     * @return array<string, array{string, string, ?string}>
     */
    public static function paths(): array
    {
        return [
            'dashboard newsletter' => ['dashboard newsletter', 'html_content', null],
            'dashboard newsletter variant B' => ['dashboard newsletter', 'html_content_b', null],
            'api create newsletter' => ['api create newsletter', 'html_content', null],
            'api create newsletter variant B' => ['api create newsletter', 'html_content_b', null],
            'api create newsletter markdown' => ['api create newsletter', 'markdown_content', null],
            'api update newsletter' => ['api update newsletter', 'html_content', null],
            'api update newsletter markdown variant B' => ['api update newsletter', 'markdown_content_b', null],
            'mcp create newsletter' => ['mcp create-newsletter-tool', 'html_content', null],
            'mcp update newsletter markdown' => ['mcp update-newsletter-tool', 'markdown_content', null],
            'dashboard sequence step' => ['dashboard sequence step', 'content', null],
            'mcp create sequence step markdown' => ['mcp create-sequence-step-tool', 'markdown_content', null],
            'mcp update sequence step' => ['mcp update-sequence-step-tool', 'html_content', null],
            'dashboard list opt-in' => ['dashboard list opt-in', 'opt_in_html_content', null],
            'mcp update list opt-in' => ['mcp update-list', 'opt_in_html_content', null],
            'dashboard create block' => ['dashboard create block', 'html_content', ValidContentConditions::BLOCK],
            'dashboard update block' => ['dashboard update block', 'html_content', ValidContentConditions::BLOCK],
            'api create block' => ['api create block', 'html_content', ValidContentConditions::BLOCK],
            'api update block' => ['api update block', 'html_content', ValidContentConditions::BLOCK],
            'dashboard create email template' => ['dashboard create email template', 'html_content', ValidContentConditions::TEMPLATE],
            'dashboard update email template' => ['dashboard update email template', 'html_content', ValidContentConditions::TEMPLATE],
            'mcp create email template' => ['mcp create-email-template-tool', 'html_content', ValidContentConditions::TEMPLATE],
            'mcp update email template' => ['mcp update-email-template-tool', 'html_content', ValidContentConditions::TEMPLATE],
        ];
    }

    #[DataProvider('paths')]
    public function test_each_save_path_runs_the_rule(string $path, string $field, ?string $refusal): void
    {
        $prefix = str_contains($path, 'template') ? self::TEMPLATE : '';
        $section = fn (string $tag): string => $prefix.self::section([self::filter('tags', [$tag])], str_contains($field, 'markdown') ? "\n\nHi\n\n" : '<p>Hi</p>');
        $record = str_contains($path, 'create') ? null : $this->store($path, $field, $prefix.'<p>Old</p>');

        $this->assertRefused($this->send($path, $record, [$field => $section('ghost')]), $field, $refusal ?? 'Section 1: the tag "ghost" does not exist.');

        $saved = $this->send($path, $record, [$field => $section('vip')]);
        $refusal === null ? $this->assertSaved($saved) : $this->assertRefused($saved, $field, $refusal);

        if ($record !== null && $refusal === null && ! str_contains($field, 'markdown')) {
            // R1: a tag deleted after the save does not block an unrelated edit.
            $record = $this->store($path, $field, $section('vip'));
            Tenant::run($this->user->client_id, fn () => Tag::query()->where('name', 'vip')->delete());
            $this->assertSaved($this->send($path, $record, [$field => '<p>New</p>'.$section('vip')]));
        }
    }

    public function test_subjects_and_preview_texts_are_not_checked_for_sections(): void
    {
        $newsletter = $this->store('dashboard newsletter', 'html_content', '<p>Hi</p>');

        $this->assertSaved($this->send('dashboard newsletter', $newsletter, ['subject' => 'Use data-bm-condition', 'preview_text' => '<div data-bm-condition="[">']));
    }

    /**
     * A section with the condition as entity-encoded JSON. A "%name%" string
     * becomes a bare placeholder that the test replaces with an id.
     *
     * @param  array<array-key, mixed>  $condition
     */
    private static function section(array $condition, string $inner = '<p>x</p>'): string
    {
        $json = (string) preg_replace('/"(%\w+%)"/', '$1', (string) json_encode($condition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return '<div data-bm-condition="'.htmlspecialchars($json, ENT_QUOTES).'">'.$inner.'</div>';
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<string, mixed>
     */
    private static function filter(string $category, array $values): array
    {
        return ['connector' => 'and', 'category' => $category, 'mode' => 'any', 'values' => $values];
    }

    /**
     * @return array<string, mixed>
     */
    private static function attribute(string $value): array
    {
        return self::filter('attributes', [['key' => 'plan', 'operator' => 'equals', 'value' => $value]]);
    }

    private function store(string $path, string $field, string $html): Model
    {
        return Tenant::run($this->user->client_id, function () use ($path, $field, $html): Model {
            if (str_contains($path, 'newsletter')) {
                $newsletter = Newsletter::factory()->for($this->user)->withAbTest()->create();
                (str_ends_with($field, '_b') ? $newsletter->messageB : $newsletter->messageA)->update(['html_content' => $html]);

                return $newsletter;
            }

            if (str_contains($path, 'step')) {
                $step = SequenceStep::factory()->for(Sequence::factory()->for($this->user))->create(['status' => SequenceStatus::Draft]);
                $step->message->update(['html_content' => $html]);

                return $step;
            }

            if (str_contains($path, 'list')) {
                $list = MailList::factory()->for($this->user)->create(['opt_in_enabled' => true]);
                $identity = EmailIdentity::factory()->for($this->user)->create();
                $list->message()->create([
                    'user_id' => $this->user->id, 'email_identity_id' => $identity->id, 'from_email' => $identity->email,
                    'subject' => 'Confirm', 'html_content' => $html, 'text_content' => 'Confirm', 'markdown_content' => '',
                ]);

                return $list;
            }

            return (str_contains($path, 'block') ? Block::factory() : EmailTemplate::factory())->for($this->user)->create(['html_content' => $html]);
        });
    }

    /**
     * @param  array<string, string>  $fields
     */
    private function send(string $path, ?Model $record, array $fields): TestResponse|ToolResponse
    {
        $id = $record?->getKey();
        $user = $this->user;
        $identity = Tenant::run($user->client_id, fn (): int => EmailIdentity::query()->value('id') ?? EmailIdentity::factory()->for($user)->create()->id);
        $html = array_key_exists('markdown_content', $fields) ? [] : ['html_content' => '<p>Hi</p>'];
        $newsletter = ['title' => 'News', 'subject' => 'Hi', ...$html, 'ab_test_enabled' => true, 'subject_b' => 'Hi', 'html_content_b' => '<p>Hi</p>', ...$fields];
        $step = ['delay_type' => 'days', 'delay_days' => 1, 'email_identity_id' => $identity, ...$fields];
        $named = ['name' => 'Name '.($id ?? 'new'), ...$fields];
        $mcp = ByoMailerServer::actingAs($user);
        $web = $this->actingAs($user);

        if (str_starts_with($path, 'api')) {
            Sanctum::actingAs($user, ['*']);
        }

        return match ($path) {
            'dashboard newsletter' => $web->patch(route('newsletters.content.update', $id), $newsletter),
            'api create newsletter' => $this->postJson('/api/v1/newsletters', [...$newsletter, 'status' => 'draft']),
            'api update newsletter' => $this->patchJson("/api/v1/newsletters/{$id}", $fields),
            'mcp create-newsletter-tool' => $mcp->tool(CreateNewsletterTool::class, ['title' => 'News', ...$fields]),
            'mcp update-newsletter-tool' => $mcp->tool(UpdateNewsletterTool::class, ['newsletter_id' => $id, ...$fields]),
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
                'opt_in_enabled' => true, 'opt_in_subject' => 'Confirm', 'opt_in_email_identity_id' => $identity, ...$named,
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

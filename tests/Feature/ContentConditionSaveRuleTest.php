<?php

namespace Tests\Feature;

use App\Models\MailList;
use App\Models\Segment;
use App\Models\Tag;
use App\Models\Topic;
use App\Models\User;
use App\Rules\ValidContentConditions;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The save rule of conditional sections (QA matrix C): shapes, caps,
 * references in the client, the unchanged-value pass and the save paths.
 */
class ContentConditionSaveRuleTest extends TestCase
{
    use RefreshDatabase;

    private const BACKSTOP = 'Remove the text "data-bm-condition" and any svg or math element from the email body.';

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
        $vip = self::section([self::filter('tags', ['vip'])]);

        return [
            'a tag section' => [$vip, null],
            'a list, a topic and a segment' => [self::section([self::filter('lists', ['%list%'])]).self::section([self::filter('topics', ['%topic%'])]).self::section(['segment_id' => '%segment%']), null],
            'an archived segment' => [self::section(['segment_id' => '%archived%']), null],
            'an attribute that is set' => [self::section([self::filter('attributes', [['key' => 'plan', 'operator' => 'is_set']])]), null],
            'no section and an unbalanced div' => ['<div><p>old</p>', null],
            'the attribute name in text' => ['<p>Use data-bm-condition</p>', self::BACKSTOP],
            'a section in an svg' => ["<svg>{$vip}</svg>", self::BACKSTOP],
            'a condition on a p' => [$vip.'<p data-bm-condition="[]">x</p>', 'Section 2: a condition must be on a div.'],
            'a condition on an end tag' => ['<div>x</div data-bm-condition="[]">', 'Section 1: a condition must be on a div.'],
            'no mode' => [self::section([['category' => 'tags', 'values' => ['vip']]]), 'Section 1: a match mode is required for this filter.'],
            'an attribute filter with no values' => [self::section([self::filter('attributes', [])]), 'Section 1: choose an attribute for this filter.'],
            'a bad attribute operator' => [self::section([self::filter('attributes', [['key' => 'plan', 'operator' => 'like', 'value' => 'a']])]), 'Section 1: the selected operator is not valid for an attribute filter.'],
            'an empty attribute value' => [self::section([self::attribute('')]), 'Section 1: enter a value for the attribute "plan".'],
            'a list id that is not a number' => [self::section([self::filter('lists', ['abc'])]), 'Section 1: choose at least one list.'],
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
}

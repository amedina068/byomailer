<?php

namespace Tests\Feature;

use App\Models\Message;
use App\Models\Newsletter;
use App\Models\User;
use App\Support\Liquid;
use App\Support\Liquid\LiquidException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SafeHtmlLiquidTest extends TestCase
{
    use RefreshDatabase;

    private const UNSAFE_CONTENT = 'contains unsafe HTML content.';

    private const SCRIPT_TAG = 'contains unsafe HTML. The <script> tag is not allowed.';

    private const UNSAFE_RENDER = 'The rendered email contains unsafe HTML. Correct the content and send again.';

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function splitWordProvider(): array
    {
        $href = '<a href="java{% if true %}{% endif %}script:alert(1)">x</a>';
        $script = '<scr{% comment %}{% endcomment %}ipt>alert(1)</scr{% comment %}{% endcomment %}ipt>';
        $handler = '<a on{{ "" }}click="x">y</a>';

        return [
            'html href' => ['html_content', $href, self::UNSAFE_CONTENT],
            'html script' => ['html_content', $script, self::SCRIPT_TAG],
            'html handler' => ['html_content', $handler, self::UNSAFE_CONTENT],
            'markdown href' => ['markdown_content', "<div>\n{$href}\n</div>", self::UNSAFE_CONTENT],
            'markdown script' => ['markdown_content', "<div>\n{$script}\n</div>", self::SCRIPT_TAG],
            'markdown handler' => ['markdown_content', "<div>\n{$handler}\n</div>", self::UNSAFE_CONTENT],
            'markdown link destination' => ['markdown_content', '[x](java{% if a %}{% endif %}script:alert(1))', self::UNSAFE_CONTENT],
        ];
    }

    #[DataProvider('splitWordProvider')]
    public function test_liquid_cannot_join_a_forbidden_word_after_the_check(string $field, string $content, string $message): void
    {
        Sanctum::actingAs(User::factory()->create(), ['*']);

        $this->postJson('/api/v1/newsletters', ['title' => 'Split', $field => $content, 'status' => 'draft'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$field => 'The '.str_replace('_', ' ', $field).' '.$message]);
    }

    public function test_liquid_that_is_safe_without_its_tags_still_saves(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['*']);

        $this->postJson('/api/v1/newsletters', [
            'title' => 'Safe',
            'html_content' => '<p>{% if vip %}Hi {{ name | upcase }}{% endif %}</p><a href="{{ site_url }}">Shop</a>',
            'status' => 'draft',
        ])->assertCreated();
    }

    public function test_a_quote_inside_a_tag_in_a_markdown_link_renders_harmless(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/v1/newsletters', ['title' => 'Quote', 'markdown_content' => '[x](u{% if "a" %})', 'status' => 'draft'])
            ->assertJsonValidationErrors(['markdown_content' => 'The markdown content is not valid Liquid on line 1. Check that each {% if %} and {% for %} has its closing tag.']);

        $html = $this->postJson('/api/v1/newsletters', ['title' => 'Quote', 'markdown_content' => '[x](u{% if "a" %}v{% endif %})', 'status' => 'draft'])
            ->assertCreated()->json('data.html_content');

        $this->assertStringContainsString('href="u{% if "a" %}v{% endif %}"', $html);
        $this->assertStringContainsString('href="uv"', Liquid::render($html, []));
    }

    public function test_strip_removes_each_tag_and_output_and_keeps_the_text(): void
    {
        $this->assertSame('ab c d', Liquid::strip('a{{ x }}b {%- if y -%}c{% endif %} d'));
        $this->assertSame('<p>Hello</p>', Liquid::strip('<p>Hello</p>'));
    }

    public function test_strip_removes_invalid_liquid_by_token_and_never_throws(): void
    {
        $this->assertSame('ab', Liquid::strip('a{% if %}b'));
        $this->assertSame('a', Liquid::strip('a{{ x | nope: }}'));
        $this->assertSame('a{{ open', Liquid::strip('a{{ open'));
        $this->assertSame('a{% open', Liquid::strip('a{% open'));
    }

    /**
     * Content saved before the save rule, or contact data, can form a
     * forbidden shape that only the rendered HTML shows.
     *
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function renderedJoinProvider(): array
    {
        return [
            'stored split href' => ['<a href="java{% if true %}{% endif %}script:alert(1)">x</a>', []],
            'comment join' => ['<scr{% comment %}x{% endcomment %}ipt>alert(1)</scr{% comment %}x{% endcomment %}ipt>', []],
            'else join' => ['<a href="{% if a %}javascr{% else %}x{% endif %}ipt:alert(1)">y</a>', ['a' => true]],
            'contact data tag' => ['<{{ tag | strip }}>alert(1)</{{ tag | strip }}>', ['tag' => 'script']],
            'contact data href' => ['<a href="java{{ x | strip }}:alert(1)">y</a>', ['x' => 'script', 'count' => 3, 'nickname' => null, 'tags' => ['a', 'b']]],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('renderedJoinProvider')]
    public function test_the_rendered_html_of_a_liquid_message_is_checked(string $html, array $data): void
    {
        $message = $this->storedMessage($html);

        $this->assertTrue($message->usesLiquid());

        try {
            $message->render($html, $data);
            $this->fail('The unsafe rendered HTML reached the mail.');
        } catch (LiquidException $exception) {
            $this->assertSame(self::UNSAFE_RENDER, $exception->getMessage());
        }
    }

    public function test_safe_branches_of_a_liquid_message_still_render(): void
    {
        $html = '<a href="{% if a %}javascr{% else %}x{% endif %}ipt:alert(1)">y</a>';

        $this->assertSame('<a href="xipt:alert(1)">y</a>', $this->storedMessage($html)->render($html, ['a' => false]));
    }

    public function test_a_plain_message_does_not_run_the_rendered_check(): void
    {
        $data = ['topic' => 'javascript: the basics'];

        $this->assertSame('<p>javascript: the basics</p>', $this->storedMessage('<p>{{ topic }}</p>')->render('<p>{{ topic }}</p>', $data));

        $this->expectExceptionMessage(self::UNSAFE_RENDER);
        $this->storedMessage('<p>{{ topic | strip }}</p>')->render('<p>{{ topic | strip }}</p>', $data);
    }

    /**
     * A message saved with no request, so no save rule ran.
     */
    private function storedMessage(string $html): Message
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);

        $newsletter = Newsletter::factory()->for($user)->create();
        $newsletter->message->update(['subject' => 'Hi', 'preview_text' => null, 'html_content' => $html, 'text_content' => null]);

        return $newsletter->message->fresh();
    }
}

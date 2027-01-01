<?php

namespace Tests\Feature;

use App\Models\Block;
use App\Models\EmailTemplate;
use App\Models\Message;
use App\Models\Newsletter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * An email that was stored before Liquid sends the same as before until an
 * author changes its content.
 */
class LegacyPlaceholdersTest extends TestCase
{
    use RefreshDatabase;

    private const LIQUID = '<p>{% if name %}YES{% endif %}</p>';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->actingAsTenant($this->user->client_id);
    }

    /**
     * @param  array<string, string>  $content
     */
    #[DataProvider('storedContent')]
    public function test_the_migration_marks_only_the_messages_that_have_more_than_placeholders(array $content, bool $marked): void
    {
        $message = $this->storedMessage($content);

        $this->assertSame($marked, $message->legacy_placeholders);
        $this->assertFalse($message->usesLiquid());
    }

    /**
     * @return array<string, array{array<string, string>, bool}>
     */
    public static function storedContent(): array
    {
        return [
            'plain' => [['html_content' => '<p>{{ name }} {{address.city}}</p>'], false],
            'tag in the body' => [['html_content' => self::LIQUID], true],
            'filter in the subject' => [['subject' => 'Hi {{ name | upcase }}'], true],
            'tag in the preview text' => [['preview_text' => '{% if a %}b{% endif %}'], true],
        ];
    }

    public function test_the_migration_reads_the_blocks_and_the_template_of_a_message(): void
    {
        Block::factory()->for($this->user)->create(['name' => 'vip', 'html_content' => self::LIQUID]);
        $template = EmailTemplate::factory()->for($this->user)->create(['html_content' => self::LIQUID.'{{ content }}']);

        $this->assertTrue($this->storedMessage(['html_content' => '{{ block.vip }}'])->legacy_placeholders);
        $this->assertTrue($this->storedMessage(['email_template_id' => $template->id, 'template_slot_content' => 'x'])->legacy_placeholders);
    }

    public function test_a_change_of_the_content_turns_on_liquid(): void
    {
        $message = $this->storedMessage(['html_content' => self::LIQUID]);

        $message->update(['from_name' => 'New sender']);
        $this->assertFalse($message->fresh()->usesLiquid());

        $message->update(['html_content' => self::LIQUID.'<p>More</p>']);
        $this->assertTrue($message->fresh()->usesLiquid());
    }

    public function test_the_html_that_a_send_writes_from_the_template_does_not_turn_on_liquid(): void
    {
        $template = EmailTemplate::factory()->for($this->user)->create(['html_content' => self::LIQUID.'{{ content }}']);
        $message = $this->storedMessage(['email_template_id' => $template->id, 'template_slot_content' => 'x']);

        $message->forceFill(['html_content' => $message->composedHtml(), 'text_content' => $message->composedText()])->save();

        $this->assertTrue($message->fresh()->legacy_placeholders);
        $this->assertFalse($message->fresh()->usesLiquid());
    }

    public function test_a_new_message_uses_liquid(): void
    {
        $message = Newsletter::factory()->for($this->user)->create()->message;
        $message->update(['html_content' => self::LIQUID]);

        $this->assertTrue($message->fresh()->usesLiquid());
    }

    public function test_the_check_command_says_that_a_stored_message_sends_as_before(): void
    {
        $message = $this->storedMessage(['html_content' => self::LIQUID]);

        $this->artisan('messages:liquid-check')
            ->expectsOutput("Client {$message->client_id}, Newsletter {$message->messageable_id}: Sends as before. Liquid starts after you change the content.")
            ->assertSuccessful();
    }

    /**
     * @param  array<string, mixed>  $content
     */
    private function storedMessage(array $content): Message
    {
        $message = Newsletter::factory()->for($this->user)->create()->message;

        // The query builder skips the model events, as a row from an old version.
        Message::query()->whereKey($message->id)->update(['html_content' => '<p>Hi</p>', 'text_content' => null, 'subject' => 'Hi', ...$content]);
        (require database_path('migrations/2027_01_01_000001_add_legacy_placeholders_to_messages_table.php'))->up();

        return $message->fresh();
    }

    /**
     * Each save makes the text from the HTML again, and an older version made
     * a different text from the same HTML.
     */
    public function test_a_new_text_from_the_same_html_does_not_turn_on_liquid(): void
    {
        $message = $this->storedMessage(['html_content' => self::LIQUID, 'text_content' => '[Go](https://x.example.com)']);

        $message->update(['html_content' => self::LIQUID, 'text_content' => 'Go (https://x.example.com)']);

        $this->assertTrue($message->fresh()->legacy_placeholders);
        $this->assertSame('[Go](https://x.example.com)', $message->fresh()->text_content);
    }
}

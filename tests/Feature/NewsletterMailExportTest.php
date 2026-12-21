<?php

namespace Tests\Feature;

use App\Models\Block;
use App\Models\Contact;
use App\Models\ContactMail;
use App\Models\Message;
use App\Models\Newsletter;
use App\Models\User;
use App\Services\NewsletterMailExport;
use App\Support\Liquid\LiquidException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class NewsletterMailExportTest extends TestCase
{
    use RefreshDatabase;

    private const VIP_SECTION = '<div data-bm-condition="[{&quot;category&quot;:&quot;tags&quot;,&quot;mode&quot;:&quot;any&quot;,&quot;values&quot;:[&quot;vip&quot;]}]"><p>VIP code 1234</p></div>';

    public function test_export_requires_authentication(): void
    {
        $newsletter = Newsletter::factory()->create();

        $this->get(route('newsletters.export', $newsletter->id))->assertRedirect(route('login'));
    }

    public function test_export_streams_status_recipient_and_personalized_body(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $newsletter = Newsletter::factory()->for($user)->create();
        $newsletter->message->forceFill([
            'subject' => 'Hello {{ name }}',
            'text_content' => "Hi {{ name }},\nLeave: {{ unsubscribe_url }}",
        ])->save();
        $contact = Contact::factory()->for($user)->create(['email' => 'alice@example.com', 'name' => 'Alice']);
        $mail = ContactMail::factory()->forNewsletter($newsletter)->for($contact)->create([
            'message_id' => $newsletter->message->id,
            'subject' => 'Hello {{ name }}',
            'template_data' => ['name' => 'Alice'],
            'status' => 'delivered',
            'delivered_at' => '2026-09-01 10:00:00',
        ]);

        $response = $this->actingAs($user)->get(route('newsletters.export', $newsletter->id));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $response->assertDownload("newsletter-{$newsletter->id}-mails.csv");

        $rows = $this->csvRows($response);
        $this->assertSame(NewsletterMailExport::columns(), array_keys($rows[0]));
        $this->assertCount(1, $rows);
        $this->assertSame('alice@example.com', $rows[0]['email']);
        $this->assertSame('Alice', $rows[0]['name']);
        $this->assertSame('delivered', $rows[0]['status']);
        $this->assertSame('Hello Alice', $rows[0]['subject']);
        $this->assertSame('2026-09-01 10:00:00', $rows[0]['delivered_at']);
        $this->assertStringContainsString('Hi Alice,', $rows[0]['body']);
        $this->assertStringContainsString('/unsubscribe/'.$mail->uuid, $rows[0]['body']);
        $this->assertStringNotContainsString('{{', $rows[0]['body']);
    }

    public function test_export_derives_body_from_html_and_expands_blocks_when_text_is_missing(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        Block::factory()->create([
            'user_id' => $user->id,
            'client_id' => $user->client_id,
            'name' => 'footer',
            'html_content' => '<p>Sent by Acme</p>',
        ]);
        $newsletter = Newsletter::factory()->for($user)->create();
        $newsletter->message->forceFill([
            'html_content' => '<p>Welcome {{ name }}</p>{{ block.footer }}',
            'text_content' => null,
        ])->save();
        ContactMail::factory()->forNewsletter($newsletter)->create([
            'contact_id' => Contact::factory()->for($user),
            'message_id' => $newsletter->message->id,
            'template_data' => ['name' => 'Bob'],
        ]);

        $rows = $this->csvRows($this->actingAs($user)->get(route('newsletters.export', $newsletter->id)));

        $this->assertStringContainsString('Welcome Bob', $rows[0]['body']);
        $this->assertStringContainsString('Sent by Acme', $rows[0]['body']);
        $this->assertStringNotContainsString('<p>', $rows[0]['body']);
    }

    public function test_export_filters_by_status(): void
    {
        $user = User::factory()->create();
        $newsletter = Newsletter::factory()->for($user)->create();
        ContactMail::factory()->forNewsletter($newsletter)->create([
            'contact_id' => Contact::factory()->for($user)->state(['email' => 'bounced@example.com']),
            'status' => 'bounced',
        ]);
        ContactMail::factory()->forNewsletter($newsletter)->create([
            'contact_id' => Contact::factory()->for($user)->state(['email' => 'ok@example.com']),
            'status' => 'delivered',
        ]);

        $rows = $this->csvRows($this->actingAs($user)->get(route('newsletters.export', [$newsletter->id, 'status' => 'bounced'])));

        $this->assertSame(['bounced@example.com'], array_column($rows, 'email'));
    }

    public function test_export_only_includes_mails_of_the_newsletter(): void
    {
        $user = User::factory()->create();
        $newsletter = Newsletter::factory()->for($user)->create();
        $otherNewsletter = Newsletter::factory()->for($user)->create();
        ContactMail::factory()->forNewsletter($newsletter)->create([
            'contact_id' => Contact::factory()->for($user)->state(['email' => 'mine@example.com']),
        ]);
        ContactMail::factory()->forNewsletter($otherNewsletter)->create([
            'contact_id' => Contact::factory()->for($user)->state(['email' => 'other@example.com']),
        ]);

        $rows = $this->csvRows($this->actingAs($user)->get(route('newsletters.export', $newsletter->id)));

        $this->assertSame(['mine@example.com'], array_column($rows, 'email'));
    }

    public function test_export_of_another_clients_newsletter_returns_not_found(): void
    {
        $owner = User::factory()->create();
        $newsletter = Newsletter::factory()->for($owner)->create();
        ContactMail::factory()->forNewsletter($newsletter)->create([
            'contact_id' => Contact::factory()->for($owner),
        ]);

        $this->actingAs(User::factory()->create())
            ->get(route('newsletters.export', $newsletter->id))
            ->assertNotFound();
    }

    public function test_export_marks_the_ab_variant_of_each_mail(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $newsletter = Newsletter::factory()->for($user)->withAbTest()->create();
        $messageB = Message::query()->where('messageable_id', $newsletter->id)->where('variant', 'b')->firstOrFail();
        ContactMail::factory()->forNewsletter($newsletter)->create([
            'contact_id' => Contact::factory()->for($user),
            'message_id' => $messageB->id,
        ]);

        $rows = $this->csvRows($this->actingAs($user)->get(route('newsletters.export', $newsletter->id)));

        $this->assertSame('B', $rows[0]['variant']);
    }

    public function test_export_escapes_values_that_a_spreadsheet_reads_as_formulas(): void
    {
        $user = User::factory()->create();
        $newsletter = Newsletter::factory()->for($user)->create();
        ContactMail::factory()->forNewsletter($newsletter)->create([
            'contact_id' => Contact::factory()->for($user)->state(['name' => '=HYPERLINK("http://evil.test")']),
        ]);

        $rows = $this->csvRows($this->actingAs($user)->get(route('newsletters.export', $newsletter->id)));

        $this->assertSame('\'=HYPERLINK("http://evil.test")', $rows[0]['name']);
    }

    public function test_export_ignores_nested_template_data_values(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $newsletter = Newsletter::factory()->for($user)->create();
        $newsletter->message->forceFill(['text_content' => 'Hi {{ name }}'])->save();
        ContactMail::factory()->forNewsletter($newsletter)->create([
            'contact_id' => Contact::factory()->for($user),
            'message_id' => $newsletter->message->id,
            'template_data' => ['name' => 'Cleo', 'contact' => ['name' => 'Nested']],
        ]);

        $rows = $this->csvRows($this->actingAs($user)->get(route('newsletters.export', $newsletter->id)));

        $this->assertSame('Hi Cleo', $rows[0]['body']);
    }

    public function test_export_renders_liquid_with_the_stored_template_data_of_each_mail(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $newsletter = $this->liquidNewsletter($user, '<p>{% if vip %}Gold{% else %}Basic{% endif %} {{ name }}</p>');
        $this->liquidMail($newsletter, ['name' => 'Ann', 'vip' => 'yes']);
        $this->liquidMail($newsletter, ['name' => 'Bob', 'vip' => null]);

        $rows = $this->csvRows($this->actingAs($user)->get(route('newsletters.export', $newsletter->id)));

        $this->assertSame('VIP Ann', $rows[0]['subject']);
        $this->assertSame('Gold Ann', trim($rows[0]['body']));
        $this->assertSame('Hello Bob', $rows[1]['subject']);
        $this->assertSame('Basic Bob', trim($rows[1]['body']));
    }

    public function test_a_liquid_export_runs_the_same_queries_for_two_and_for_six_mails(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        Block::factory()->create(['user_id' => $user->id, 'client_id' => $user->client_id, 'name' => 'footer', 'html_content' => '<p>Acme</p>']);
        $newsletter = $this->liquidNewsletter($user, '<p>{% if vip %}Gold{% endif %} {{ name }}</p>{{ block.footer }}');
        $queries = [];

        foreach ([2, 6] as $count) {
            ContactMail::query()->delete();

            for ($i = 0; $i < $count; $i++) {
                $this->liquidMail($newsletter, ['name' => "Contact {$i}", 'vip' => 'yes']);
            }

            $response = $this->actingAs($user)->get(route('newsletters.export', $newsletter->id));
            DB::enableQueryLog();
            DB::flushQueryLog();
            $rows = $this->csvRows($response);
            $queries[$count] = count(DB::getQueryLog());
            DB::disableQueryLog();

            $this->assertCount($count, $rows);
            $this->assertStringContainsString('Gold Contact 0', $rows[0]['body']);
            $this->assertStringContainsString('Acme', $rows[0]['body']);
        }

        $this->assertSame($queries[2], $queries[6]);
    }

    public function test_a_liquid_render_error_keeps_the_raw_content_and_the_export_continues(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $newsletter = $this->liquidNewsletter($user, '<p>{% if vip %}Gold{% endif %} {{ 10 | divided_by: count }}</p>');
        $this->liquidMail($newsletter, ['vip' => 'yes', 'count' => 0]);
        $this->liquidMail($newsletter, ['vip' => 'yes', 'count' => 2]);

        $rows = $this->csvRows($this->actingAs($user)->get(route('newsletters.export', $newsletter->id)));

        $this->assertCount(2, $rows);
        $this->assertSame('{% if vip %}Gold{% endif %} {{ 10 | divided_by: count }}', trim($rows[0]['body']));
        $this->assertSame('Gold 5', trim($rows[1]['body']));
    }

    public function test_a_section_is_hidden_in_the_export_also_with_a_stored_text_body(): void
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $newsletter = $this->liquidNewsletter($user, '<p>Hi {{ name }}</p>'.self::VIP_SECTION);
        $newsletter->message->forceFill(['text_content' => "Hi {{ name }}\nVIP code 1234"])->save();
        $this->liquidMail($newsletter, ['name' => 'Bob']);

        $rows = $this->csvRows($this->actingAs($user)->get(route('newsletters.export', $newsletter->id)));

        $this->assertSame('Hi Bob', trim($rows[0]['body']));
    }

    public function test_a_render_error_in_a_message_with_a_section_leaves_the_body_empty(): void
    {
        Exceptions::fake();
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $newsletter = $this->liquidNewsletter($user, '<p>{{ 10 | divided_by: count }}</p>'.self::VIP_SECTION);
        $this->liquidMail($newsletter, ['count' => 0]);

        $rows = $this->csvRows($this->actingAs($user)->get(route('newsletters.export', $newsletter->id)));

        $this->assertSame('', $rows[0]['body']);
    }

    public function test_render_errors_are_reported_one_time_for_each_export(): void
    {
        Exceptions::fake();
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);
        $newsletter = $this->liquidNewsletter($user, '<p>{% if vip %}Gold{% endif %} {{ 10 | divided_by: count }}</p>');

        foreach (range(1, 3) as $i) {
            $this->liquidMail($newsletter, ['vip' => 'yes', 'count' => 0]);
        }

        $rows = $this->csvRows($this->actingAs($user)->get(route('newsletters.export', $newsletter->id)));

        $this->assertCount(3, $rows);
        $this->assertStringContainsString('{{ 10 | divided_by: count }}', $rows[2]['body']);
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(LiquidException::class);
    }

    public function test_export_rejects_a_status_longer_than_fifty_characters(): void
    {
        $user = User::factory()->create();
        $newsletter = Newsletter::factory()->for($user)->create();

        $this->actingAs($user)
            ->get(route('newsletters.export', [$newsletter->id, 'status' => str_repeat('a', 51)]))
            ->assertSessionHasErrors(['status' => 'The status field must not be greater than 50 characters.']);
    }

    private function liquidNewsletter(User $user, string $html): Newsletter
    {
        $newsletter = Newsletter::factory()->for($user)->create();
        $newsletter->message->forceFill([
            'subject' => '{% if vip %}VIP{% else %}Hello{% endif %} {{ name }}',
            'html_content' => $html,
            'text_content' => null,
        ])->save();

        return $newsletter;
    }

    /**
     * @param  array<string, mixed>  $templateData
     */
    private function liquidMail(Newsletter $newsletter, array $templateData): void
    {
        ContactMail::factory()->forNewsletter($newsletter)->create([
            'contact_id' => Contact::factory()->for($newsletter->user),
            'message_id' => $newsletter->message->id,
            'subject' => null,
            'template_data' => $templateData,
        ]);
    }

    /**
     * @return list<array<string, string>>
     */
    private function csvRows(TestResponse $response): array
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $response->streamedContent());
        rewind($stream);

        $header = fgetcsv($stream);
        $rows = [];

        while (($row = fgetcsv($stream)) !== false) {
            $rows[] = array_combine($header, $row);
        }

        fclose($stream);

        return $rows;
    }
}

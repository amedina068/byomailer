<?php

namespace Tests\Feature;

use App\Jobs\SendNewsletterChunkJob;
use App\Models\Contact;
use App\Models\EmailIdentity;
use App\Models\MailList;
use App\Models\Newsletter;
use App\Models\Segment;
use App\Models\Tag;
use App\Models\Topic;
use App\Models\User;
use App\Services\NewsletterTransport;
use App\Services\UserMailerFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\PendingMail;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\SentMessage;
use Tests\TestCase;

/**
 * T-037: success checks 1 and 2 of PLAN.md with the HTML that the editor
 * writes (tests/Fixtures/conditional-sections.html), from the save to the
 * sent mail. Check 3 is LegacyContentRenderTest and LegacyDraftSaveTest.
 */
class ContentConditionsEndToEndTest extends TestCase
{
    use RefreshDatabase;

    /** The condition of the outer section of the fixture: tag "vip". */
    private const VIP = '[{&quot;connector&quot;:&quot;and&quot;,&quot;category&quot;:&quot;tags&quot;,&quot;mode&quot;:&quot;any&quot;,&quot;values&quot;:[&quot;vip&quot;]}]';

    private const SECTION_TEXT = ['VIP-only text', 'VIP perk', 'Nested text'];

    private User $user;

    private EmailIdentity $identity;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->actingAsTenant($this->user->client_id);
        $this->identity = EmailIdentity::factory()->for($this->user)->create(['configuration_set_name' => 'cs-end-to-end']);
        Tag::factory()->for($this->user)->create(['name' => 'vip']);
        Tag::factory()->for($this->user)->create(['name' => 'Tom & "Jerry" <3 🎉']);

        config(['mail.use_ses_api' => false]);
        Mail::mailer('array')->getSymfonyTransport()->flush();
        $factory = Mockery::mock(UserMailerFactory::class);
        $factory->shouldReceive('mailerFor')->andReturnUsing(fn (): PendingMail => new PendingMail(Mail::mailer('array')));
        $this->app->instance(UserMailerFactory::class, $factory);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function conditions(): array
    {
        return [
            'check 1: tag vip' => ['tag'],
            'check 2: an attribute' => ['attribute'],
            'check 2: a list' => ['list'],
            'check 2: a topic' => ['topic'],
            'check 2: a segment' => ['segment'],
        ];
    }

    /**
     * The fixture saves through the dashboard content step byte for byte.
     * The chunk job sends the section text, in the HTML and in the text
     * part, only to the contact who matches the outer condition.
     */
    #[DataProvider('conditions')]
    public function test_only_the_matching_contact_gets_the_section(string $category): void
    {
        $topic = Topic::factory()->for($this->user)->create();
        $list = MailList::factory()->for($this->user)->create(['opt_in_enabled' => true]);
        $oslo = ['connector' => 'and', 'category' => 'attributes', 'mode' => 'all', 'values' => [['key' => 'city', 'operator' => 'equals', 'value' => 'Oslo']]];
        $segment = Segment::factory()->create(['client_id' => $this->user->client_id, 'filters' => [$oslo]]);
        [$condition, $join] = match ($category) {
            'tag' => [[self::filter('tags', ['vip'])], fn (Contact $contact) => $contact->tags()->attach(Tag::query()->where('name', 'vip')->sole())],
            'attribute' => [[$oslo], fn (Contact $contact) => $contact->update(['extra_attributes' => ['city' => 'Oslo']])],
            'list' => [[self::filter('lists', [$list->id])], fn (Contact $contact) => $contact->lists()->attach($list, ['opted_in_at' => now()])],
            'topic' => [[self::filter('topics', [$topic->id])], fn (Contact $contact) => $contact->topics()->attach($topic)],
            'segment' => [['segment_id' => $segment->id], fn (Contact $contact) => $contact->update(['extra_attributes' => ['city' => 'Oslo']])],
        };
        $fixture = self::fixture();
        $html = str_replace(self::VIP, htmlspecialchars((string) json_encode($condition), ENT_QUOTES), $fixture);
        $this->assertSame($category === 'tag', $html === $fixture);

        [$member, $other] = Contact::factory()->count(2)->for($this->user)->create();
        $join($member);
        [$toMember, $toOther] = $this->saveAndSend($html, $member, $other);

        foreach (['Hello everyone.', 'Footer for everyone.', ...self::SECTION_TEXT] as $text) {
            $this->assertSame(2, substr_count($toMember, $text), "{$text} in the HTML and the text to the member");
            $this->assertSame(in_array($text, self::SECTION_TEXT, true) ? 0 : 2, substr_count($toOther, $text), "{$text} to the other contact");
        }
    }

    /**
     * The nested section has mode "none" for the tag 'Tom & "Jerry" <3 🎉'.
     * A VIP who has that tag gets the outer section without the nested one.
     */
    public function test_a_vip_with_the_excluded_tag_does_not_get_the_nested_section(): void
    {
        $contact = Contact::factory()->for($this->user)->create();
        $contact->tags()->attach(Tag::query()->pluck('id'));

        [$toContact] = $this->saveAndSend(self::fixture(), $contact);

        $this->assertSame(2, substr_count($toContact, 'VIP-only text'), 'in the HTML and the text');
        $this->assertSame(2, substr_count($toContact, 'VIP perk'), 'in the HTML and the text');
        $this->assertSame(0, substr_count($toContact, 'Nested text'));
    }

    /**
     * The fixture saved through the API reaches the test send. The test
     * recipient has tag vip and no plan, so the attribute section is hidden.
     */
    public function test_the_fixture_saved_through_the_api_reports_the_hidden_count_on_a_test_send(): void
    {
        $newsletter = Newsletter::factory()->for($this->user)->create();
        $newsletter->message()->update(['email_identity_id' => $this->identity->id, 'from_email' => $this->identity->email]);
        Contact::factory()->for($this->user)->create(['email' => $this->user->email])->tags()->attach(Tag::query()->where('name', 'vip')->sole());

        Sanctum::actingAs($this->user, ['*']);
        $this->patchJson("/api/v1/newsletters/{$newsletter->id}", ['html_content' => self::fixture()])
            ->assertOk();

        $this->actingAs($this->user, 'web')->post(route('newsletters.test-mail', $newsletter))
            ->assertSessionHas('success', "Test sent to {$this->user->email}. 1 of 3 conditional sections is hidden in this test, because your contact record does not match it.");
    }

    /**
     * Save the HTML through the dashboard content step, check that it is
     * stored byte for byte, and send it to the contacts with the chunk job.
     *
     * @return list<string> the HTML part and the text part of each mail, in contact order
     */
    private function saveAndSend(string $html, Contact ...$contacts): array
    {
        $newsletter = Newsletter::factory()->for($this->user)->create();
        $this->actingAs($this->user)
            ->patch(route('newsletters.content.update', $newsletter), ['title' => 'News', 'subject' => 'News', 'html_content' => $html])
            ->assertValid();
        $this->assertSame($html, $newsletter->message()->value('html_content'));

        $this->sendChunk($newsletter, ...$contacts);

        return Mail::mailer('array')->getSymfonyTransport()->messages()
            ->map(fn (SentMessage $sent): string => $sent->getOriginalMessage()->getHtmlBody().'|'.$sent->getOriginalMessage()->getTextBody())
            ->values()
            ->all();
    }

    private function sendChunk(Newsletter $newsletter, Contact ...$contacts): void
    {
        $newsletter->update(['status' => 'queued']);
        $newsletter->message()->update(['email_identity_id' => $this->identity->id, 'from_email' => $this->identity->email]);
        $newsletter = $newsletter->fresh() ?? $newsletter;

        (new SendNewsletterChunkJob(
            newsletter: $newsletter,
            user: $this->user,
            fromEmail: $this->identity->email,
            fromName: 'Sender',
            contactIds: array_map(fn (Contact $contact): int => $contact->id, $contacts),
            templateName: null,
            message: $newsletter->message,
            tenantName: null,
        ))->handle(app(NewsletterTransport::class));
    }

    /**
     * The HTML that the editor writes. The Vitest test of the editor also
     * drops the newline at the end of the file.
     */
    private static function fixture(): string
    {
        return (string) preg_replace('/\n$/', '', (string) file_get_contents(base_path('tests/Fixtures/conditional-sections.html')));
    }

    /**
     * @param  list<int|string>  $values
     * @return array<string, mixed>
     */
    private static function filter(string $category, array $values): array
    {
        return ['connector' => 'and', 'category' => $category, 'mode' => 'any', 'values' => $values];
    }
}

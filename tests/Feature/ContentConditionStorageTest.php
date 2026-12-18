<?php

namespace Tests\Feature;

use App\Actions\SendNewsletterTestMail;
use App\Jobs\SendNewsletterChunkJob;
use App\Jobs\SendOptInEmailJob;
use App\Jobs\SendSequenceContactMailJob;
use App\Models\Block;
use App\Models\Contact;
use App\Models\ContactMail;
use App\Models\EmailIdentity;
use App\Models\MailList;
use App\Models\Message;
use App\Models\Newsletter;
use App\Models\Sequence;
use App\Models\SequenceStep;
use App\Models\Tag;
use App\Models\User;
use App\Services\ContactMailExport;
use App\Services\EmailSendingGate;
use App\Services\NewsletterTransport;
use App\Services\UserMailerFactory;
use App\Support\ContentConditions;
use App\Support\Liquid\LiquidException;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\PendingMail;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia;
use Mockery;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * T-034 and T-035: each send path stores the condition results of the
 * contact in `contact_mails.template_data.bm_condition`, and history and
 * export read them back with no new evaluation.
 */
class ContentConditionStorageTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private EmailIdentity $identity;

    private Tag $vipTag;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->identity = EmailIdentity::factory()->for($this->user)->create(['configuration_set_name' => 'cs-storage']);
        $this->actingAsTenant($this->user->client_id);
        $this->vipTag = Tag::factory()->for($this->user)->create(['name' => 'vip']);

        config(['mail.use_ses_api' => false]);
        Mail::mailer('array')->getSymfonyTransport()->flush();
        $factory = Mockery::mock(UserMailerFactory::class);
        $factory->shouldReceive('mailerFor')->andReturnUsing(fn (): PendingMail => new PendingMail(Mail::mailer('array')));
        $this->app->instance(UserMailerFactory::class, $factory);
    }

    public function test_the_chunk_stores_the_results_of_each_contact(): void
    {
        $newsletter = $this->newsletter('<p>Hi {{ name }}</p>'.self::section(self::tags('vip'), 'VIP code'));
        [$vera, $bob] = [$this->contact('Vera', vip: true), $this->contact('Bob')];

        $this->runChunk($newsletter, $newsletter->message, $vera, $bob);

        $this->assertSame([self::key(self::tags('vip')) => true], $this->storedResults($vera));
        $this->assertSame([self::key(self::tags('vip')) => false], $this->storedResults($bob));
        [$toVera, $toBob] = $this->sentEmails();
        $this->assertStringContainsString('VIP code', (string) $toVera->getHtmlBody());
        $this->assertStringNotContainsString('VIP code', (string) $toBob->getHtmlBody());
    }

    /**
     * A queued job carries no tenant from a request. The chunk job and the
     * opt-in job set the tenant of the message themselves.
     */
    public function test_the_chunk_job_and_the_opt_in_job_store_the_results_with_no_tenant_set(): void
    {
        $key = self::key(self::tags('vip'));
        $newsletter = $this->newsletter('<p>Hi</p>'.self::section(self::tags('vip'), 'VIP code'));
        $list = $this->optInList();
        [$vera, $bob] = [$this->contact('Vera', vip: true), $this->contact('Bob')];
        $message = $newsletter->message;

        Context::forgetHidden(Tenant::CONTEXT_KEY);
        $this->assertNull(Tenant::id());

        $this->runChunk($newsletter, $message, $vera, $bob);

        foreach ([$vera, $bob] as $contact) {
            (new SendOptInEmailJob($contact, $list))->handle(app(UserMailerFactory::class), app(EmailSendingGate::class));
        }

        $this->assertNull(Tenant::id());
        $this->actingAsTenant($this->user->client_id);
        $results = fn (Contact $contact, string $type): mixed => ContactMail::query()->where('contact_id', $contact->id)->where('mailable_type', $type)->sole()->template_data['bm_condition'] ?? null;
        $this->assertSame([$key => true], $results($vera, Newsletter::class));
        $this->assertSame([$key => false], $results($bob, Newsletter::class));
        $this->assertSame([$key => true], $results($vera, MailList::class));
        $this->assertSame([$key => false], $results($bob, MailList::class));
    }

    /**
     * The database requires a client for each message, so only a message
     * in memory can have none. It fails closed: the chunk does not stop,
     * and the section is hidden from a contact who matches it.
     */
    public function test_a_chunk_of_a_message_with_no_client_hides_each_section(): void
    {
        $newsletter = $this->newsletter('<p>Hi</p>'.self::section(self::tags('vip'), 'VIP code'));
        $vera = $this->contact('Vera', vip: true);
        $message = $newsletter->message;
        $message->client_id = null;

        $this->runChunk($newsletter, $message, $vera);

        $this->assertSame([self::key(self::tags('vip')) => false], $this->storedResults($vera));
        $this->assertStringNotContainsString('VIP code', implode('', array_map(fn (Email $email): string => (string) $email->getHtmlBody(), $this->sentEmails())));
    }

    public function test_a_message_with_no_section_stores_no_condition_key(): void
    {
        $newsletter = $this->newsletter('<p>Hi {{ name }}</p>');
        $bob = $this->contact('Bob');

        $this->runChunk($newsletter, $newsletter->message, $bob);

        // MySQL stores a JSON object with its keys in its own order.
        $this->assertEqualsCanonicalizing(['name', 'unsubscribe_url', 'preferences_url'], array_keys($this->mailOf($bob)->template_data));
        $this->assertArrayNotHasKey('bm_condition', $this->mailOf($bob)->template_data);
    }

    /**
     * Variant A shows a section to the tag "vip", variant B to the list
     * "news". Each contact sees only the section of its own variant, and
     * each stored map holds only the keys of that variant.
     */
    public function test_each_ab_variant_evaluates_and_stores_only_its_own_conditions(): void
    {
        $news = MailList::factory()->for($this->user)->create(['opt_in_enabled' => false]);
        $byList = [self::filter('lists', [$news->id])];
        $newsletter = Newsletter::factory()->for($this->user)->withAbTest()->create(['status' => 'queued']);
        $newsletter->messages()->update(['email_identity_id' => $this->identity->id, 'from_email' => $this->identity->email, 'text_content' => null]);
        $newsletter->messageA->update(['html_content' => '<p>A</p>'.self::section(self::tags('vip'), 'VIP offer')]);
        $newsletter->messageB->update(['html_content' => '<p>B</p>'.self::section($byList, 'News offer')]);
        $vera = $this->contact('Vera', vip: true);
        $nick = $this->contact('Nick', vip: true);
        $nick->lists()->attach($news);

        $this->runChunk($newsletter, $newsletter->messageA->fresh(), $vera);
        $this->runChunk($newsletter, $newsletter->messageB->fresh(), $nick);

        $this->assertSame([self::key(self::tags('vip')) => true], $this->storedResults($vera));
        $this->assertSame([self::key($byList) => true], $this->storedResults($nick));
        [$toVera, $toNick] = $this->sentEmails();
        $this->assertStringContainsString('<p>A</p><p>VIP offer</p>', (string) $toVera->getHtmlBody());
        $this->assertStringContainsString('<p>B</p><p>News offer</p>', (string) $toNick->getHtmlBody());
        $this->assertStringNotContainsString('VIP offer', (string) $toNick->getHtmlBody());
    }

    /**
     * T-034 v11: an author default named bm_condition or bm_condition.<key>
     * is dropped, so it cannot show a hidden section.
     */
    public function test_an_author_default_in_the_condition_namespace_does_not_show_a_section(): void
    {
        $key = self::key(self::tags('vip'));
        $newsletter = $this->newsletter('<p>Hi</p>'.self::section(self::tags('vip'), 'VIP code'));
        $newsletter->update(['content_variables' => ['bm_condition.'.$key => '1', 'bm_condition' => '1']]);
        $bob = $this->contact('Bob');

        $this->runChunk($newsletter->fresh(), $newsletter->message, $bob);

        $this->assertSame([$key => false], $this->storedResults($bob));
        $this->assertArrayNotHasKey('bm_condition.'.$key, $this->mailOf($bob)->template_data);
        $this->assertStringNotContainsString('VIP code', (string) $this->sentEmails()[0]->getHtmlBody());
    }

    /**
     * T-034 v11: the message cannot expand a block when it has no client,
     * but the mailable can. HTML with a section still renders through
     * Liquid, so the section is hidden and the attribute does not go out.
     */
    public function test_an_old_block_with_a_section_and_no_client_is_hidden(): void
    {
        Block::factory()->for($this->user)->create(['name' => 'promo', 'html_content' => self::section(self::tags('vip'), 'VIP code')]);
        $message = $this->newsletter('<p>Hi {{ name }}</p>{{ block.promo }}')->message;
        $expanded = $message->replaceBlockVariables((string) $message->html_content, $this->user->client);
        $message->setRelation('client', null);

        $this->assertFalse($message->usesLiquid());
        $this->assertSame('<p>Hi Bob</p>', $message->render($expanded, ['name' => 'Bob']));
    }

    /**
     * T-034 v11: only a compiled section reads bm_condition. A subject that
     * reads it fails the row, so a result never prints in the text.
     */
    public function test_a_subject_that_reads_bm_condition_fails_the_row(): void
    {
        Exceptions::fake();
        $key = self::key(self::tags('vip'));
        $newsletter = $this->newsletter('<p>Hi</p>'.self::section(self::tags('vip'), 'VIP code'));
        $newsletter->message->update(['subject' => 'VIP: {{ bm_condition.'.$key.' }}']);
        $vera = $this->contact('Vera', vip: true);

        $this->runChunk($newsletter, $newsletter->message->fresh(), $vera);

        $this->assertSame([], $this->sentEmails());
        $this->assertSame(LiquidException::SECTION_NOT_READABLE, $this->mailOf($vera)->failure_reason);
    }

    /**
     * A sequence step evaluates one contact for each mail: K queries for K
     * conditions. A step with no section runs no evaluator query.
     */
    public function test_a_sequence_step_stores_the_results_and_runs_one_query_per_condition_per_mail(): void
    {
        Tag::factory()->for($this->user)->create(['name' => 'gold']);
        $twoSections = '<p>Hi</p>'.self::section(self::tags('vip'), 'VIP code').self::section(self::tags('gold'), 'Gold code');

        // The first job of a test also reads the SES credentials. Run one first.
        $this->sequenceQueries('<p>Hi</p>', 1);
        $extraForThree = $this->sequenceQueries($twoSections, 3) - $this->sequenceQueries('<p>Hi</p>', 3);
        $extraForTwo = $this->sequenceQueries($twoSections, 2) - $this->sequenceQueries('<p>Hi</p>', 2);

        $this->assertSame(2, $extraForThree - $extraForTwo, 'one more mail adds one query for each of the 2 conditions');

        $vera = $this->contact('Vera', vip: true);
        $this->sequenceQueries($twoSections, 1, $vera);

        $expected = [self::key(self::tags('vip')) => true, self::key(self::tags('gold')) => false];
        $stored = (array) $this->storedResults($vera);
        // MySQL stores a JSON object with its keys in its own order.
        ksort($expected);
        ksort($stored);
        $this->assertSame($expected, $stored);
        $toVera = $this->sentEmails()[array_key_last($this->sentEmails())];
        $this->assertStringContainsString('VIP code', (string) $toVera->getHtmlBody());
        $this->assertStringNotContainsString('Gold code', (string) $toVera->getHtmlBody());
    }

    public function test_the_opt_in_job_stores_the_results_and_a_vip_sees_the_section(): void
    {
        $list = $this->optInList();
        $vera = $this->contact('Vera', vip: true);
        $bob = $this->contact('Bob');

        foreach ([$vera, $bob] as $contact) {
            (new SendOptInEmailJob($contact, $list))->handle(app(UserMailerFactory::class), app(EmailSendingGate::class));
        }

        $this->assertSame([self::key(self::tags('vip')) => true], $this->storedResults($vera));
        $this->assertSame([self::key(self::tags('vip')) => false], $this->storedResults($bob));
        [$toVera, $toBob] = $this->sentEmails();
        $this->assertStringContainsString('VIP welcome', (string) $toVera->getHtmlBody());
        $this->assertStringNotContainsString('VIP welcome', (string) $toBob->getHtmlBody());
    }

    public function test_the_test_send_stores_the_results_of_the_test_recipient(): void
    {
        $this->actingAs($this->user);
        $recipient = Contact::factory()->for($this->user)->create(['email' => $this->user->email]);
        $recipient->tags()->attach($this->vipTag);
        $newsletter = $this->newsletter('<p>Hi</p>'.self::section(self::tags('vip'), 'VIP code'));

        $contactMail = app(SendNewsletterTestMail::class)->handle($this->user, $newsletter);

        $this->assertSame([self::key(self::tags('vip')) => true], $contactMail->fresh()?->template_data['bm_condition']);
        $this->assertStringContainsString('VIP code', (string) $this->sentEmails()[0]->getHtmlBody());
    }

    /**
     * T-035: the export and the history page read the stored results. A
     * tag change after the send does not change the output, and neither
     * page runs an evaluator query.
     */
    public function test_export_and_history_read_the_stored_results_and_evaluate_nothing(): void
    {
        $newsletter = $this->newsletter('<p>Hi {{ name }}</p>'.self::section(self::tags('vip'), 'VIP code'));
        [$vera, $bob] = [$this->contact('Vera', vip: true), $this->contact('Bob')];
        $this->runChunk($newsletter, $newsletter->message, $vera, $bob);
        $before = $this->exportBodies($newsletter);

        $vera->tags()->detach();
        $bob->tags()->attach($this->vipTag);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $after = $this->exportBodies($newsletter);
        $this->actingAs($this->user)->get(route('contact-mails.show', $this->mailOf($vera)))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('contact-mails/Show')
                ->where('mail.template_data.bm_condition', [self::key(self::tags('vip')) => true]));
        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $this->assertSame($before, $after);
        $this->assertStringContainsString('VIP code', $after[0]);
        $this->assertStringNotContainsString('VIP code', $after[1]);
        $this->assertSame([], $queries->filter(fn (string $query): bool => str_contains($query, 'contact_tag') || str_contains($query, '"tags"'))->values()->all());
    }

    /**
     * T-057: the history page shows the stored message HTML with every
     * section, and the stored results next to it. It hides no section.
     */
    public function test_the_history_page_shows_the_stored_message_html_and_the_stored_results(): void
    {
        $newsletter = $this->newsletter('<p>Hi {{ name }}</p>'.self::section(self::tags('vip'), 'VIP code'));
        $bob = $this->contact('Bob');
        $this->runChunk($newsletter, $newsletter->message, $bob);
        $storedHtml = $newsletter->message->fresh()?->html_content;

        $this->assertStringContainsString('VIP code', (string) $storedHtml);
        $this->actingAs($this->user)->get(route('contact-mails.show', $this->mailOf($bob)))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('contact-mails/Show')
                ->where('mail.html_content', $storedHtml)
                ->where('mail.template_data.bm_condition', [self::key(self::tags('vip')) => false]));
    }

    /**
     * T-035: a row with no stored results, an old shape or no template data
     * shows every section hidden and gives no error.
     */
    public function test_a_row_with_no_stored_results_shows_every_section_hidden(): void
    {
        $newsletter = $this->newsletter('<p>Hi</p>'.self::section(self::tags('vip'), 'VIP code'));
        $vera = $this->contact('Vera', vip: true);
        $export = new ContactMailExport($newsletter->message, $this->user->client);
        $key = self::key(self::tags('vip'));

        foreach ([null, [], ['name' => 'Vera'], ['bm_condition' => 'yes'], ['bm_condition' => [$key => 'true']]] as $templateData) {
            $mail = ContactMail::factory()->forNewsletter($newsletter)->create([
                'client_id' => $this->user->client_id,
                'contact_id' => $vera->id,
                'message_id' => $newsletter->message->id,
                'template_data' => $templateData,
            ]);

            $body = $export->row($mail->fresh() ?? $mail)[17];

            $this->assertStringContainsString('Hi', $body);
            $this->assertStringNotContainsString('VIP code', $body, (string) json_encode($templateData));
            $mail->delete();
        }
    }

    private function optInList(): MailList
    {
        $list = MailList::factory()->for($this->user)->create(['opt_in_enabled' => true]);
        $list->message()->create([
            'user_id' => $this->user->id,
            'client_id' => $this->user->client_id,
            'email_identity_id' => $this->identity->id,
            'subject' => 'Please confirm',
            'from_email' => $this->identity->email,
            'html_content' => '<p><a href="{{ opt_in_url }}">Confirm</a></p>'.self::section(self::tags('vip'), 'VIP welcome'),
            'markdown_content' => '',
        ]);

        return $list;
    }

    /**
     * @return list<string>
     */
    private function exportBodies(Newsletter $newsletter): array
    {
        $export = new ContactMailExport($newsletter->message, $this->user->client);

        return ContactMail::query()->where('mailable_id', $newsletter->id)->orderBy('id')->with(['message', 'contact'])->get()
            ->map(fn (ContactMail $mail): string => $export->row($mail)[17])
            ->values()
            ->all();
    }

    /**
     * Run the sequence job for the mails of one new step with the HTML, for
     * new contacts or for the given contact. Gives the job's query count.
     */
    private function sequenceQueries(string $html, int $mails, ?Contact $contact = null): int
    {
        $sequence = Sequence::factory()->for($this->user)->create(['status' => 'live']);
        $step = SequenceStep::factory()->for($sequence)->create(['delay_days' => 0, 'status' => 'live']);
        $step->message()->update(['html_content' => $html, 'text_content' => null, 'email_identity_id' => $this->identity->id, 'from_email' => $this->identity->email]);
        $contacts = $contact ? [$contact] : array_map(fn (int $index): Contact => $this->contact('Reader '.$index), range(1, $mails));

        foreach ($contacts as $each) {
            $each->syncSequences([$sequence->id], true);
        }

        $claim = now()->startOfSecond();
        $ids = ContactMail::query()->where('mailable_type', SequenceStep::class)->where('mailable_id', $step->id)->orderBy('id')->pluck('id');
        ContactMail::query()->whereKey($ids)->update(['reserved_at' => $claim]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->app->call([new SendSequenceContactMailJob($this->user, $ids->all(), $claim), 'handle']);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(count($contacts), ContactMail::query()->whereKey($ids)->where('status', 'sent')->count());

        return $queries;
    }

    private function runChunk(Newsletter $newsletter, Message $message, Contact ...$contacts): void
    {
        (new SendNewsletterChunkJob(
            newsletter: $newsletter,
            user: $this->user,
            fromEmail: $this->identity->email,
            fromName: 'Sender',
            contactIds: array_map(fn (Contact $contact): int => $contact->id, $contacts),
            templateName: null,
            message: $message,
            tenantName: null,
        ))->handle(app(NewsletterTransport::class));
    }

    private function newsletter(string $html): Newsletter
    {
        $newsletter = Newsletter::factory()->for($this->user)->create(['status' => 'queued']);
        $newsletter->message()->update([
            'email_identity_id' => $this->identity->id,
            'from_email' => $this->identity->email,
            'subject' => 'News',
            'html_content' => $html,
            'text_content' => null,
        ]);

        return $newsletter->fresh() ?? $newsletter;
    }

    private function contact(string $name, bool $vip = false): Contact
    {
        $contact = Contact::factory()->for($this->user)->create(['name' => $name]);

        if ($vip) {
            $contact->tags()->attach($this->vipTag);
        }

        return $contact;
    }

    private function mailOf(Contact $contact): ContactMail
    {
        return ContactMail::query()->where('contact_id', $contact->id)->latest('id')->firstOrFail();
    }

    /**
     * @return array<string, bool>|null
     */
    private function storedResults(Contact $contact): ?array
    {
        return $this->mailOf($contact)->template_data['bm_condition'] ?? null;
    }

    /**
     * @return list<Email>
     */
    private function sentEmails(): array
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages()
            ->map(fn (SentMessage $sent): Email => $sent->getOriginalMessage())
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function tags(string $name): array
    {
        return [self::filter('tags', [$name])];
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
     * @param  array<array-key, mixed>  $condition
     */
    private static function section(array $condition, string $text): string
    {
        return '<div data-bm-condition="'.htmlspecialchars((string) json_encode($condition), ENT_QUOTES).'"><p>'.$text.'</p></div>';
    }

    /**
     * @param  array<array-key, mixed>  $condition
     */
    private static function key(array $condition): string
    {
        return (string) ContentConditions::parse(self::section($condition, 'x'))['sections'][0]['key'];
    }
}

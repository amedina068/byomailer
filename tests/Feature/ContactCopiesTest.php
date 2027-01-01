<?php

namespace Tests\Feature;

use App\Actions\SubscribeContact;
use App\Actions\UpsertContact;
use App\Jobs\SendSequenceContactMailJob;
use App\Models\BlacklistedEmail;
use App\Models\Contact;
use App\Models\ContactMail;
use App\Models\Sequence;
use App\Models\SequenceStep;
use App\Models\User;
use App\Services\ContactFilterService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\MailManager;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\Concerns\RunsJsonCommands;
use Tests\TestCase;

/**
 * An old SQLite database can have two contacts for one email. No contact of
 * the email gets mail when one of them unsubscribed. The default collation of
 * MySQL and MariaDB refuses the second contact, so this test runs on SQLite.
 */
class ContactCopiesTest extends TestCase
{
    use RefreshDatabase, RunsJsonCommands;

    private User $user;

    private Contact $first;

    private Contact $copy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->owner()->create();
        $this->actingAsTenant($this->user->client_id);
        $this->first = Contact::factory()->for($this->user)->create(['email' => 'case1@example.com']);

        try {
            $this->copy = Contact::factory()->for($this->user)->create(['email' => 'Case1@example.com']);
        } catch (UniqueConstraintViolationException) {
            $this->markTestSkipped('This database refuses a second contact for one email.');
        }
    }

    public function test_no_copy_is_a_newsletter_recipient_after_one_copy_unsubscribes(): void
    {
        $other = Contact::factory()->for($this->user)->create(['email' => 'other@example.com']);
        $this->assertCount(3, $this->recipientIds());

        $this->first->update(['unsubscribed_at' => now(), 'unsubscribed_by_contact' => true]);

        $this->assertSame([$other->id], $this->recipientIds());
        $this->assertTrue($this->copy->fresh()->isExcludedFromSending());
        $this->assertFalse($other->fresh()->isExcludedFromSending());
    }

    public function test_no_copy_is_a_newsletter_recipient_after_a_bounce_or_a_complaint(): void
    {
        BlacklistedEmail::factory()->for($this->user)->create(['email' => 'case1@example.com', 'reason' => 'complaint']);

        $this->assertSame([], $this->recipientIds());
    }

    public function test_the_unsubscribe_of_another_client_changes_nothing(): void
    {
        $stranger = User::factory()->create();
        Contact::factory()->for($stranger)->create(['email' => 'CASE1@example.com', 'unsubscribed_at' => now()]);

        $this->assertCount(2, $this->recipientIds());
    }

    public function test_a_claimed_sequence_mail_does_not_go_to_a_copy(): void
    {
        $mailManager = Mockery::mock(MailManager::class);
        $mailManager->shouldNotReceive('build');
        $this->app->instance(MailManager::class, $mailManager);
        $sequence = Sequence::factory()->for($this->user)->create();
        $step = SequenceStep::factory()->for($sequence)->create();
        $token = now()->startOfSecond();
        $mail = ContactMail::factory()->create([
            'client_id' => $this->user->client_id,
            'contact_id' => $this->copy->id,
            'mailable_type' => SequenceStep::class,
            'mailable_id' => $step->id,
            'status' => 'pending',
            'sent_at' => null,
            'reserved_at' => $token,
        ]);
        $this->first->update(['unsubscribed_at' => now()]);

        app()->call([new SendSequenceContactMailJob($this->user, [$mail->id], $token), 'handle']);

        $this->assertSame('failed', $mail->fresh()->status);
        $this->assertSame('unsubscribed', $mail->fresh()->failure_reason);
    }

    public function test_an_operator_cannot_subscribe_a_copy_of_a_contact_that_opted_out(): void
    {
        $this->first->update(['unsubscribed_at' => now(), 'unsubscribed_by_contact' => true]);
        $this->copy->update(['unsubscribed_at' => now()]);

        $this->expectException(ValidationException::class);

        app(SubscribeContact::class)->handle($this->user, $this->copy->fresh());
    }

    public function test_a_subscribe_also_clears_a_copy_that_an_operator_unsubscribed(): void
    {
        $this->first->update(['unsubscribed_at' => now(), 'unsubscribed_by_contact' => false]);
        $this->copy->update(['unsubscribed_at' => now(), 'unsubscribed_by_contact' => false]);

        app(SubscribeContact::class)->handle($this->user, $this->copy->fresh());

        $this->assertEqualsCanonicalizing([$this->first->id, $this->copy->id], $this->recipientIds());
    }

    public function test_a_refused_subscribe_keeps_the_suppression(): void
    {
        BlacklistedEmail::factory()->for($this->user)->create(['email' => 'case1@example.com', 'reason' => 'bounce']);
        $this->first->update(['unsubscribed_at' => now(), 'unsubscribed_by_contact' => true]);

        try {
            app(SubscribeContact::class)->handle($this->user, $this->copy->fresh(), removeSuppression: true);
            $this->fail('The subscribe must be refused.');
        } catch (ValidationException) {
            $this->assertSame(1, BlacklistedEmail::query()->count());
        }
    }

    public function test_an_add_uses_the_copy_with_the_same_text_and_then_the_oldest(): void
    {
        $upsert = app(UpsertContact::class);

        $this->assertTrue($upsert->handle($this->user, 'Case1@example.com')->is($this->copy));
        $this->assertTrue($upsert->handle($this->user, 'CASE1@example.com')->is($this->first));
        $this->assertSame(2, Contact::query()->count());
    }

    public function test_a_user_can_edit_a_copy_but_cannot_give_it_the_text_of_the_other(): void
    {
        $this->actingAs($this->user)->patch(route('contacts.update', $this->copy), ['email' => 'Case1@example.com', 'name' => 'Ada'])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->user)->patch(route('contacts.update', $this->copy), ['email' => 'case1@example.com', 'name' => 'Ada'])
            ->assertSessionHasErrors('email');

        $this->assertSame('Ada', $this->copy->fresh()->name);
    }

    public function test_the_command_and_the_doctor_report_the_copies_and_change_nothing(): void
    {
        $this->first->update(['unsubscribed_at' => now(), 'unsubscribed_by_contact' => true]);
        $before = Contact::query()->orderBy('id')->get()->toArray();

        [$exit, $json] = $this->runJson('byomailer:contacts:duplicates');

        $this->assertSame(0, $exit);
        $this->assertSame(1, $json['data']['total']);
        $this->assertTrue($json['data']['emails'][0]['blocked']);
        $this->assertSame([$this->first->id, $this->copy->id], array_column($json['data']['emails'][0]['contacts'], 'id'));
        $this->artisan('byomailer:contacts:duplicates')->expectsOutputToContain('1 of 1 emails')->assertSuccessful();

        [, $doctor] = $this->runJson('byomailer:doctor');
        $this->assertSame('warn', collect($doctor['data']['checks'])->firstWhere('id', 'contact_copies')['status']);
        $this->assertSame($before, Contact::query()->orderBy('id')->get()->toArray());
    }

    public function test_the_command_refuses_a_limit_that_is_not_a_number(): void
    {
        [$exit] = $this->runJson('byomailer:contacts:duplicates', ['--limit' => 'all']);

        $this->assertSame(2, $exit);
    }

    /**
     * @return list<int>
     */
    private function recipientIds(): array
    {
        return app(ContactFilterService::class)
            ->newsletterRecipientsQuery($this->user->client_id, [])
            ->orderBy('id')
            ->pluck('id')
            ->all();
    }
}

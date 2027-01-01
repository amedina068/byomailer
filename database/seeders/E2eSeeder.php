<?php

namespace Database\Seeders;

use App\Enums\IdentityStatus;
use App\Enums\NewsletterStatus;
use App\Enums\SequenceStatus;
use App\Models\Automation;
use App\Models\Block;
use App\Models\Client;
use App\Models\Contact;
use App\Models\ContactMail;
use App\Models\ContactMailClick;
use App\Models\EmailIdentity;
use App\Models\EmailLog;
use App\Models\EmailTemplate;
use App\Models\MailList;
use App\Models\Message;
use App\Models\Newsletter;
use App\Models\Project;
use App\Models\Segment;
use App\Models\Sequence;
use App\Models\SequenceStep;
use App\Models\Tag;
use App\Models\Topic;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Support\Tenant;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * The known state for the Playwright end-to-end tests in tests/e2e/.
 *
 * It makes one owner account with a known password, one tag and one contact.
 * It makes no AWS credentials and no sender identity, so no page calls AWS.
 */
class E2eSeeder extends Seeder
{
    public const EMAIL = 'e2e@example.com';

    public const PASSWORD = 'password';

    public const CONTACT_EMAIL = 'seeded.contact@example.com';

    public const TAG_NAME = 'e2e-seeded-tag';

    public const SENT_NEWSLETTER_TITLE = 'E2E sent newsletter';

    /** The mail in the unsubscribe and preferences links of accessibility.spec.ts. */
    public const LINK_MAIL_UUID = '00000000-0000-4000-8000-000000000001';

    /** The mail in the opt-in link of accessibility.spec.ts. */
    public const OPT_IN_MAIL_UUID = '00000000-0000-4000-8000-000000000002';

    public function run(): void
    {
        // The account has a known password.
        if (app()->isProduction()) {
            throw new RuntimeException('The end-to-end seeder does not run in production.');
        }

        $client = Client::factory()->create([
            'name' => 'E2E Company',
            'timezone' => 'UTC',
        ]);

        $user = User::factory()->owner()->for($client)->create([
            'name' => 'E2E Owner',
            'email' => self::EMAIL,
        ]);

        Tenant::run($client->id, function () use ($user): void {
            Tag::factory()->for($user)->create(['name' => self::TAG_NAME]);

            $contact = Contact::factory()->for($user)->create([
                'email' => self::CONTACT_EMAIL,
                'name' => 'Seeded Contact',
            ]);

            $this->seedSentNewsletterWithClicks($user, $contact);
            $this->seedOneOfEachRecord($user, $contact);
        });
    }

    /**
     * A sent newsletter with two delivered mails. The seeded contact clicked
     * the named link "black-friday". The other contact clicked a plain link.
     */
    private function seedSentNewsletterWithClicks(User $user, Contact $contact): void
    {
        // The message has no sender identity, so the seeder makes no identity.
        $newsletter = Newsletter::factory()
            ->for($user)
            ->has(Message::factory()->for($user)->state([
                'email_identity_id' => null,
                'subject' => 'The sale starts now',
                'html_content' => '<p><a href="https://example.com/sale" data-bm-link="black-friday">Shop the sale</a></p>',
            ]), 'message')
            ->create([
                'title' => self::SENT_NEWSLETTER_TITLE,
                'status' => NewsletterStatus::Sent,
                'sent_at' => now(),
            ]);

        $otherContact = Contact::factory()->for($user)->create([
            'email' => 'clicked.blog@example.com',
            'name' => 'Blog Reader',
        ]);

        foreach ([[$contact, 'https://example.com/sale?utm_source=e2e', 'black-friday'], [$otherContact, 'https://example.com/blog', null]] as [$recipient, $link, $linkName]) {
            $mail = ContactMail::factory()->for($recipient)->for($newsletter, 'mailable')->create([
                'status' => 'opened',
                'sent_at' => now(),
                'delivered_at' => now(),
                'opened_at' => now(),
                'clicked_at' => now(),
            ]);

            ContactMailClick::factory()->create([
                'contact_mail_id' => $mail->id,
                'contact_id' => $recipient->id,
                'link' => $link,
                'link_name' => $linkName,
            ]);
        }
    }

    /**
     * One record for each detail page and form that accessibility.spec.ts opens.
     */
    private function seedOneOfEachRecord(User $user, Contact $contact): void
    {
        $list = MailList::factory()->for($user)->create(['name' => 'E2E list']);
        $list->contacts()->attach($contact);
        Segment::factory()->create(['client_id' => $user->client_id, 'name' => 'E2E segment']);
        Project::factory()->for($user)->create(['name' => 'E2E project']);
        EmailTemplate::factory()->for($user)->create(['name' => 'E2E template', 'html_content' => '<p>Hello</p><p>{{ content }}</p>']);
        Block::factory()->for($user)->create(['name' => 'e2e-block', 'html_content' => '<p>Thank you.</p>']);
        Automation::factory()->for($user)->create(['name' => 'E2E automation', 'is_live' => false]);

        // The factory of the step uses this identity for its email. If no identity
        // exists, it makes a verified one, and visual-automation-send-email.spec.ts
        // needs an account with no verified sender.
        EmailIdentity::factory()->for($user)->create([
            'email' => 'sender@example.com',
            'original_email' => 'sender@example.com',
            'domain' => 'example.com',
            'mail_from_subdomain' => 'mas.example.com',
            'identity_status' => IdentityStatus::Pending,
            'verified_at' => null,
        ]);

        $sequence = Sequence::factory()->for($user)->create(['name' => 'E2E sequence', 'status' => SequenceStatus::Draft]);
        $step = SequenceStep::factory()->for($sequence)->create(['status' => SequenceStatus::Draft]);
        SequenceStep::withoutGlobalScopes()->findOrFail($step->getKey())->message()->update([
            'subject' => 'Welcome',
            'html_content' => '<p>Welcome to the club.</p>',
        ]);

        // The endpoint is off, so no test sends a request to example.com.
        WebhookEndpoint::factory()->for($user)->inactive()->create([
            'url' => 'https://example.com/webhooks/byomailer',
            'description' => 'E2E endpoint',
        ]);
        EmailLog::factory()->create([
            'client_id' => $user->client_id,
            'operation' => 'SendEmail',
            'recipient' => $contact->email,
            'status' => 'delivered',
        ]);
        Newsletter::factory()
            ->for($user)
            ->has(Message::factory()->for($user)->state([
                'email_identity_id' => null,
                'subject' => 'Draft subject',
                'html_content' => '<p>Draft.</p>',
            ]), 'message')
            ->create(['title' => 'E2E draft newsletter', 'status' => NewsletterStatus::Draft]);

        // This contact opens the links in its emails, so the seeded contact does not change.
        $reader = Contact::factory()->for($user)->create(['email' => 'link.reader@example.com', 'name' => 'Link Reader']);
        $list->contacts()->attach($reader);
        Topic::factory()->for($user)->create(['list_id' => $list->id, 'name' => 'Product news', 'description' => 'New features.']);
        ContactMail::factory()->for($reader)->for(Newsletter::query()->where('title', self::SENT_NEWSLETTER_TITLE)->firstOrFail(), 'mailable')->create(['uuid' => self::LINK_MAIL_UUID]);
        ContactMail::factory()->for($reader)->for($list, 'mailable')->create(['uuid' => self::OPT_IN_MAIL_UUID]);
    }
}

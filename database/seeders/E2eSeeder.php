<?php

namespace Database\Seeders;

use App\Enums\NewsletterStatus;
use App\Models\Client;
use App\Models\Contact;
use App\Models\ContactMail;
use App\Models\ContactMailClick;
use App\Models\Message;
use App\Models\Newsletter;
use App\Models\Tag;
use App\Models\User;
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
}

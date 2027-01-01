<?php

namespace Database\Seeders;

use App\Actions\CreateAccount;
use App\Actions\UpdateMailList;
use App\Enums\NewsletterStatus;
use App\Enums\SequenceStatus;
use App\Enums\UserRole;
use App\Models\Block;
use App\Models\Contact;
use App\Models\ContactMail;
use App\Models\EmailCredential;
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
use App\Support\Instance\ApiTokens;
use App\Support\Tenant;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The demo data of one QA persona council instance. Only qa/up.sh runs it.
 *
 * Org A has an owner (the instance owner), an editor and a viewer. Org B has
 * one owner. Each password and API token is new for each instance. The
 * seeder writes the accounts, the tokens and the ids of the demo records to
 * storage/qa-facts.json, and qa/up.sh prints them as JSON.
 *
 * All addresses use example.com. The AWS keys are fake, and the instance
 * sends mail through the log mailer, so nothing reaches SES.
 */
class QaCouncilSeeder extends Seeder
{
    /** @var array{accounts: list<array<string, string>>, api_tokens: array<string, array<string, mixed>>, records: array<string, mixed>} */
    private array $facts = ['accounts' => [], 'api_tokens' => [], 'records' => []];

    public function __construct(
        private CreateAccount $createAccount,
        private UpdateMailList $updateMailList,
    ) {}

    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('The QA council seeder does not run in production.');
        }

        $ownerA = $this->account('Olivia Owner', 'owner.a@example.com', 'Acme Outdoors', 'A', 'owner');
        $ownerA->forceFill(['is_owner' => true])->save();
        $editorA = $this->teammate($ownerA, 'Eddie Editor', 'editor.a@example.com', UserRole::Editor);
        $viewerA = $this->teammate($ownerA, 'Vera Viewer', 'viewer.a@example.com', UserRole::Viewer);
        $ownerB = $this->account('Bruno Owner', 'owner.b@example.com', 'Globex Labs', 'B', 'org_admin');

        Tenant::run($ownerA->client_id, fn () => $this->seedOrgA($ownerA));
        Tenant::run($ownerB->client_id, fn () => $this->seedOrgB($ownerB));

        $this->token('owner_a', $ownerA, ['read', 'write']);
        $this->token('editor_a', $editorA, ['read', 'write']);
        $this->token('viewer_a', $viewerA, ['read']);
        $this->token('owner_b', $ownerB, ['read', 'write']);

        File::put(storage_path('qa-facts.json'), (string) json_encode($this->facts, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        File::chmod(storage_path('qa-facts.json'), 0600);
    }

    /**
     * A new client with its first admin user, the same way as the setup page.
     */
    private function account(string $name, string $email, string $orgName, string $org, string $role): User
    {
        $password = $this->password();
        $user = $this->createAccount->handle(['name' => $name, 'email' => $email, 'password' => $password, 'timezone' => 'UTC']);
        $user->forceFill(['email_verified_at' => now()])->save();
        $user->client->forceFill(['name' => $orgName, 'postal_address' => '100 Example Street, Springfield, 00000, US'])->save();

        $this->remember($user, $password, $org, $role);

        return $user;
    }

    private function teammate(User $owner, string $name, string $email, UserRole $role): User
    {
        $password = $this->password();
        $user = User::query()->create([
            'client_id' => $owner->client_id,
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'role' => $role->value,
        ]);
        $user->forceFill(['email_verified_at' => now(), 'uuid' => (string) Str::uuid()])->save();

        $this->remember($user, $password, 'A', $role->value);

        return $user;
    }

    private function remember(User $user, string $password, string $org, string $role): void
    {
        $this->facts['accounts'][] = [
            'key' => Str::before($user->email, '@'),
            'org' => $org,
            'org_name' => (string) $user->client?->name,
            'role' => $role,
            'name' => $user->name,
            'email' => $user->email,
            'password' => $password,
        ];
    }

    private function password(): string
    {
        return 'Qa-'.Str::random(16);
    }

    /**
     * @param  list<string>  $abilities
     */
    private function token(string $key, User $user, array $abilities): void
    {
        $this->facts['api_tokens'][$key] = [
            'email' => $user->email,
            'abilities' => $abilities,
            'token' => ApiTokens::create($user, 'qa-council '.$key, $abilities)->plainTextToken,
        ];
    }

    private function seedOrgA(User $owner): void
    {
        $identity = $this->sender($owner, 'news@example.com', 'Acme News');
        $tags = $this->tags($owner, ['vip', 'gold', 'Sales & Marketing', 'beta-tester', 'churn-risk']);
        $lists = $this->lists($owner, $identity);
        $this->contactsA($owner, $tags, $lists);
        $segment = $this->segmentsA($owner);

        $this->facts['records'] += [
            'org_a_list_ids' => $lists->map(fn (MailList $list): int => $list->id)->all(),
            'org_a_segment_id' => $segment->id,
            'org_a_newsletter_plain_id' => $this->plainNewsletter($owner, $identity)->id,
            'org_a_newsletter_conditional_id' => $this->conditionalNewsletter($owner, $identity)->id,
            'org_a_newsletter_legacy_tag_id' => $this->legacyTagNewsletter($owner, $identity)->id,
            'org_a_newsletter_sent_id' => $this->sentNewsletter($owner, $identity)->id,
            'org_a_sequence_id' => $this->sequence($owner, $identity)->id,
            'org_a_block_id' => $this->block($owner)->id,
            'org_a_email_template_id' => $this->template($owner)->id,
        ];
    }

    private function seedOrgB(User $owner): void
    {
        $identity = $this->sender($owner, 'hello@example.com', 'Globex Hello');
        $tags = $this->tags($owner, ['vip', 'internal']);
        $list = MailList::query()->create(['user_id' => $owner->id, 'client_id' => $owner->client_id, 'name' => 'Globex customers']);

        $contact = $this->contact($owner, 'globex.contact@example.com', 'Gina Globex', ['plan' => 'enterprise', 'country' => 'US']);
        $contact->tags()->sync([$tags['vip']->id]);
        $contact->syncLists([$list->id]);

        $newsletter = $this->newsletter($owner, $identity, 'Globex secret roadmap', 'Globex only: our secret roadmap', '<p>Globex internal plans. Org A must never see this text.</p>');

        $this->facts['records'] += [
            'org_b_list_id' => $list->id,
            'org_b_contact_id' => $contact->id,
            'org_b_newsletter_id' => $newsletter->id,
            'org_b_tag_id' => $tags['vip']->id,
        ];
    }

    /**
     * A verified sender and fake AWS keys. The log mailer accepts each mail,
     * so a test send and a newsletter send succeed with no SES.
     */
    private function sender(User $owner, string $email, string $name): EmailIdentity
    {
        EmailCredential::factory()->for($owner)->create([
            'access_key' => 'AKIAQACOUNCILFAKE000',
            'secret_key' => 'qa-council-fake-secret-key-not-real-0000000',
            'region' => 'us-east-1',
            'aws_account_id' => '000000000000',
            'production_access_enabled' => true,
            'max_24_hour_send' => 50000,
            'max_send_rate' => 14,
        ]);

        return EmailIdentity::factory()->for($owner)->create([
            'email' => $email,
            'original_email' => $email,
            'name' => $name,
            'domain' => 'example.com',
            'mail_from_subdomain' => 'mail.example.com',
            'region' => 'us-east-1',
            'configuration_set_name' => 'qa-council',
        ]);
    }

    /**
     * @param  list<string>  $names
     * @return array<string, Tag>
     */
    private function tags(User $owner, array $names): array
    {
        $tags = [];

        foreach ($names as $name) {
            $tags[$name] = Tag::query()->create(['user_id' => $owner->id, 'client_id' => $owner->client_id, 'name' => $name]);
        }

        return $tags;
    }

    /**
     * Three lists. "Beta program" asks for opt-in and has an opt-in email.
     *
     * @return Collection<string, MailList>
     */
    private function lists(User $owner, EmailIdentity $identity): Collection
    {
        $topics = [
            'Customers' => ['Product news', 'Tips & tricks'],
            'Newsletter' => ['Weekly digest'],
            'Beta program' => [],
        ];

        $lists = collect($topics)->map(function (array $topicNames, string $name) use ($owner): MailList {
            $list = MailList::query()->create(['user_id' => $owner->id, 'client_id' => $owner->client_id, 'name' => $name]);

            foreach ($topicNames as $topicName) {
                Topic::query()->create(['user_id' => $owner->id, 'client_id' => $owner->client_id, 'list_id' => $list->id, 'name' => $topicName]);
            }

            return $list;
        });

        $this->updateMailList->handle($owner, $lists['Beta program'], [
            'opt_in_enabled' => true,
            'opt_in_subject' => 'Confirm your place in the Acme beta',
            'opt_in_html_content' => '<p>Hi {{ name }},</p><p>Please confirm that you want to join the beta.</p><p><a href="{{ opt_in_url }}">Yes, add me</a></p>',
            'opt_in_email_identity_id' => $identity->id,
        ]);

        return $lists;
    }

    /**
     * Each row: email, name, tags, lists and custom attributes. The first two
     * rows are users of org A, so their test sends use these tags.
     *
     * @param  array<string, Tag>  $tags
     * @param  Collection<string, MailList>  $lists
     */
    private function contactsA(User $owner, array $tags, Collection $lists): void
    {
        $rows = [
            ['owner.a@example.com', 'Olivia Owner', ['vip'], ['Customers'], ['plan' => 'pro', 'country' => 'MX', 'signup_date' => '2025-03-14']],
            ['editor.a@example.com', 'Eddie Editor', ['gold'], ['Customers', 'Newsletter'], ['plan' => 'free', 'country' => 'US', 'signup_date' => '2026-01-09']],
            ['ana.vip@example.com', 'Ana Vip', ['vip', 'gold'], ['Customers'], ['plan' => 'enterprise', 'country' => 'MX', 'signup_date' => '2024-11-02']],
            ['ben.gold@example.com', 'Ben Gold', ['gold'], ['Customers'], ['plan' => 'pro', 'country' => 'ES', 'signup_date' => '2025-07-21']],
            ['carla.sales@example.com', 'Carla Sales', ['Sales & Marketing'], ['Newsletter'], ['plan' => 'free', 'country' => 'MX', 'signup_date' => '2026-05-30']],
            ['dan.beta@example.com', 'Dan Beta', ['beta-tester'], ['Beta program'], ['plan' => 'pro', 'country' => 'US', 'signup_date' => '2026-02-11']],
            ['eva.risk@example.com', 'Eva Risk', ['churn-risk'], ['Customers'], ['plan' => 'free', 'country' => 'ES', 'signup_date' => '2023-09-01']],
            ['farid.plain@example.com', 'Farid Plain', [], ['Newsletter'], ['plan' => 'free', 'country' => 'US']],
            ['gus.noattrs@example.com', 'Gus No Attributes', [], ['Customers'], []],
            ['hana.unsub@example.com', 'Hana Unsubscribed', ['vip'], ['Customers'], ['plan' => 'pro', 'country' => 'MX', 'signup_date' => '2025-12-24']],
        ];

        foreach ($rows as [$email, $name, $tagNames, $listNames, $attributes]) {
            $contact = $this->contact($owner, $email, $name, $attributes);
            $contact->tags()->sync(array_map(fn (string $tag): int => $tags[$tag]->id, $tagNames));
            $listIds = array_map(fn (string $list): int => $lists[$list]->id, $listNames);
            $contact->syncLists($listIds);
            $contact->subscribeToListTopics($listIds);
        }

        Contact::query()->where('email', 'hana.unsub@example.com')->update(['unsubscribed_at' => now()->subDays(3), 'unsubscribed_by_contact' => true]);
    }

    /**
     * @param  array<string, string>  $attributes
     */
    private function contact(User $owner, string $email, string $name, array $attributes): Contact
    {
        $contact = Contact::query()->create([
            'user_id' => $owner->id,
            'client_id' => $owner->client_id,
            'email' => $email,
            'name' => $name,
            'extra_attributes' => $attributes,
        ]);
        $contact->syncAttributeDefinitions();

        return $contact;
    }

    private function segmentsA(User $owner): Segment
    {
        Segment::query()->create([
            'client_id' => $owner->client_id,
            'name' => 'Old leads',
            'description' => 'An archived segment.',
            'filters' => [self::tagFilter('churn-risk')],
            'archived_at' => now()->subWeek(),
        ]);

        return Segment::query()->create([
            'client_id' => $owner->client_id,
            'name' => 'Pro customers in Mexico',
            'description' => 'Plan is pro and country is MX.',
            'filters' => [[
                'connector' => 'and',
                'category' => 'attributes',
                'mode' => 'all',
                'values' => [
                    ['key' => 'plan', 'operator' => 'equals', 'value' => 'pro'],
                    ['key' => 'country', 'operator' => 'equals', 'value' => 'MX'],
                ],
            ]],
        ]);
    }

    private function plainNewsletter(User $owner, EmailIdentity $identity): Newsletter
    {
        $markdown = "# Spring update\n\nHi {{ name }},\n\nOur spring catalog is ready.\n\n[Unsubscribe]({{ unsubscribe_url }})";
        $newsletter = $this->newsletter($owner, $identity, 'Spring update (plain)', 'Spring is here, {{ name }}', Str::markdown($markdown));
        $newsletter->message?->update(['markdown_content' => $markdown]);

        return $newsletter;
    }

    /**
     * Three sections. For the owner of org A (tag vip, country MX), the vip
     * section and the nested MX section show, and the gold section hides.
     */
    private function conditionalNewsletter(User $owner, EmailIdentity $identity): Newsletter
    {
        $mexico = [['connector' => 'and', 'category' => 'attributes', 'mode' => 'all', 'values' => [['key' => 'country', 'operator' => 'equals', 'value' => 'MX']]]];
        $html = '<p>Hi {{ name }}, here is the VIP launch.</p>'
            .self::section([self::tagFilter('vip')], '<p>VIP early access code: VIP-2026.</p>'.self::section($mexico, '<p>Free shipping in Mexico.</p>'))
            .self::section([self::tagFilter('gold')], '<p>Gold members get double points.</p>')
            .'<p><a href="{{ unsubscribe_url }}">Unsubscribe</a></p>';

        return $this->newsletter($owner, $identity, 'VIP launch (conditional sections)', 'The VIP launch is here', $html);
    }

    /**
     * Content from before Liquid with text that looks like a broken tag.
     * The author can still edit and save it.
     */
    private function legacyTagNewsletter(User $owner, EmailIdentity $identity): Newsletter
    {
        $html = '<p>Hi {{ first name }},</p><p>Use the code {% off %} at checkout for 20% off.</p><p><a href="{{ unsubscribe_url }}">Unsubscribe</a></p>';

        return $this->newsletter($owner, $identity, 'Old promo (legacy text)', 'Your old promo code', $html);
    }

    private function sentNewsletter(User $owner, EmailIdentity $identity): Newsletter
    {
        $newsletter = $this->newsletter($owner, $identity, 'Winter recap (sent)', 'Winter recap', '<p>Thanks for a great winter.</p><p><a href="{{ unsubscribe_url }}">Unsubscribe</a></p>');
        $newsletter->forceFill(['status' => NewsletterStatus::Sent, 'scheduled_at' => now()->subDays(4), 'sent_at' => now()->subDays(4)])->save();

        $states = ['sent', 'opened', 'clicked', 'opened'];
        $recipients = Contact::query()
            ->whereIn('email', ['ana.vip@example.com', 'ben.gold@example.com', 'eva.risk@example.com', 'gus.noattrs@example.com'])
            ->get();

        foreach ($recipients as $index => $contact) {
            ContactMail::factory()->for($contact)->forNewsletter($newsletter)->{$states[$index]}()->create([
                'subject' => 'Winter recap',
                'from_email' => $identity->email,
                'from_name' => $identity->name,
                'template_data' => [],
            ]);
        }

        return $newsletter;
    }

    /**
     * A draft newsletter with its message, the same way as "New newsletter".
     * The factory is not used, because it adds a random sender.
     */
    private function newsletter(User $owner, EmailIdentity $identity, string $title, string $subject, string $html): Newsletter
    {
        $newsletter = Newsletter::query()->create([
            'user_id' => $owner->id,
            'client_id' => $owner->client_id,
            'title' => $title,
            'scheduled_at' => null,
            'status' => NewsletterStatus::Draft,
            'filters' => [],
        ]);

        $newsletter->message()->create([
            'user_id' => $owner->id,
            'client_id' => $owner->client_id,
            'email_identity_id' => $identity->id,
            'subject' => $subject,
            'from_email' => $identity->email,
            'from_name' => $identity->name,
            'markdown_content' => '',
            'html_content' => $html,
            'text_content' => null,
        ]);

        return $newsletter;
    }

    private function sequence(User $owner, EmailIdentity $identity): Sequence
    {
        $sequence = Sequence::query()->create([
            'user_id' => $owner->id,
            'client_id' => $owner->client_id,
            'name' => 'Onboarding',
            'status' => SequenceStatus::Draft,
            'filters' => [],
        ]);

        $steps = [
            ['Welcome to Acme', '<p>Welcome, {{ name }}!</p>'.self::section([self::tagFilter('vip')], '<p>As a VIP, you get a personal guide.</p>')],
            ['Your first week', '<p>Here are three tips for your first week.</p>'],
        ];

        foreach ($steps as $index => [$subject, $html]) {
            $step = SequenceStep::query()->create([
                'sequence_id' => $sequence->id,
                'delay_days' => $index * 2,
                'delay_type' => 'days',
                'status' => SequenceStatus::Draft,
            ]);
            $step->message()->create([
                'user_id' => $owner->id,
                'client_id' => $owner->client_id,
                'email_identity_id' => $identity->id,
                'subject' => $subject,
                'from_email' => $identity->email,
                'from_name' => $identity->name,
                'markdown_content' => '',
                'html_content' => $html.'<p><a href="{{ unsubscribe_url }}">Unsubscribe</a></p>',
                'text_content' => null,
            ]);
        }

        return $sequence;
    }

    private function block(User $owner): Block
    {
        return Block::query()->create([
            'user_id' => $owner->id,
            'client_id' => $owner->client_id,
            'name' => 'footer_signature',
            'html_content' => '<p>Thanks for reading, {{ name }}.<br>The Acme Outdoors team</p>',
        ]);
    }

    private function template(User $owner): EmailTemplate
    {
        return EmailTemplate::query()->create([
            'user_id' => $owner->id,
            'client_id' => $owner->client_id,
            'name' => 'Acme branded wrapper',
            'html_content' => '<div style="padding:24px;font-family:sans-serif"><h2>Acme Outdoors</h2><div>{{ content }}</div><p style="color:#6b7280">100 Example Street, Springfield</p></div>',
            'is_default' => false,
        ]);
    }

    /**
     * @return array{connector: string, category: string, mode: string, values: list<string>}
     */
    private static function tagFilter(string $tag): array
    {
        return ['connector' => 'and', 'category' => 'tags', 'mode' => 'any', 'values' => [$tag]];
    }

    /**
     * A conditional section in the format that the email editor saves.
     *
     * @param  list<array<string, mixed>>  $condition
     */
    private static function section(array $condition, string $inner): string
    {
        return '<div data-bm-condition="'.htmlspecialchars((string) json_encode($condition), ENT_QUOTES).'">'.$inner.'</div>';
    }
}

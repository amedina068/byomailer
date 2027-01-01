<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\WritesJsonOutput;
use App\Support\ContactCopies;
use Illuminate\Console\Command;

/**
 * Lists the emails that have more than one contact in a client, because the
 * letter case is different. It changes nothing.
 */
class ContactDuplicatesCommand extends Command
{
    use WritesJsonOutput;

    protected $signature = 'byomailer:contacts:duplicates
        {--client= : Show only the contacts of this client id}
        {--limit=100 : The maximum number of emails to show}
        {--json : Write one JSON object to stdout}';

    protected $description = 'List the contacts that have the same email in a different letter case (read-only)';

    public function handle(): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $client = $this->option('client');
        $clientId = $client === null ? null : filter_var($client, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($limit === false || $clientId === false) {
            return $this->failWith(self::EXIT_BAD_INPUT, 'invalid_option', 'The options --limit and --client must be whole numbers from 1.', 'Run php artisan byomailer:contacts:duplicates --help.');
        }

        $total = ContactCopies::count($clientId);
        $emails = $total === 0 ? collect() : ContactCopies::list($limit, $clientId);

        if (! $this->wantsJson()) {
            $this->render($emails->all(), $total);
        }

        return $this->respond(self::EXIT_OK, ['total' => $total, 'emails' => $emails->all()]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $emails
     */
    private function render(array $emails, int $total): void
    {
        if ($total === 0) {
            $this->components->info('No email has more than one contact.');

            return;
        }

        $this->table(
            ['Client', 'Contact', 'Email', 'Created', 'Unsubscribed', 'By the contact', 'Suppression', 'Gets mail'],
            collect($emails)->flatMap(fn (array $email): array => array_map(fn (array $contact): array => [
                $email['client_id'],
                $contact['id'],
                $contact['email'],
                $contact['created_at'],
                $contact['unsubscribed_at'] ?? '-',
                $contact['unsubscribed_by_contact'] ? 'yes' : 'no',
                $contact['suppression'] ?? '-',
                $email['blocked'] ? 'no' : 'yes',
            ], $email['contacts'])),
        );

        $this->line(sprintf('  %d of %d emails with more than one contact.', count($emails), $total));
        $this->components->info('Nothing was changed. If one contact of an email unsubscribed, no contact of that email gets mail.');
    }
}

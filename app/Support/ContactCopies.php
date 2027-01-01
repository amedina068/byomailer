<?php

namespace App\Support;

use App\Models\Contact;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Finds the emails that have more than one contact in a client, for example
 * `ada@example.com` and `Ada@example.com`. BYOMailer made such contacts on
 * SQLite before the lookup ignored the letter case. This class only reads.
 */
class ContactCopies
{
    /**
     * The number of emails that have more than one contact.
     */
    public static function count(?int $clientId = null): int
    {
        return DB::query()->fromSub(self::repeatedEmails($clientId), 'repeated')->count();
    }

    /**
     * The first repeated emails, each with its contacts from old to new.
     *
     * @return Collection<int, array{client_id: int, email: string, blocked: bool, contacts: list<array{id: int, email: string, created_at: string|null, unsubscribed_at: string|null, unsubscribed_by_contact: bool, suppression: string|null}>}>
     */
    public static function list(int $limit, ?int $clientId = null): Collection
    {
        return self::repeatedEmails($clientId)
            ->orderBy('client_id')
            ->orderBy('email_key')
            ->limit($limit)
            ->get()
            ->map(function (object $row): array {
                $contacts = Contact::withoutGlobalScopes()
                    ->where('client_id', $row->client_id)
                    ->whereEmail($row->email_key)
                    ->orderBy('id')
                    ->get()
                    ->map(self::describe(...));

                return [
                    'client_id' => (int) $row->client_id,
                    'email' => (string) $row->email_key,
                    'blocked' => $contacts->contains(fn (array $contact): bool => $contact['unsubscribed_at'] !== null || $contact['suppression'] !== null),
                    'contacts' => array_values($contacts->all()),
                ];
            });
    }

    private static function repeatedEmails(?int $clientId): Builder
    {
        return DB::table('contacts')
            ->select(['client_id', 'email_key'])
            ->when($clientId !== null, fn (Builder $query) => $query->where('client_id', $clientId))
            ->groupBy('client_id', 'email_key')
            ->havingRaw('COUNT(*) > 1');
    }

    /**
     * @return array{id: int, email: string, created_at: string|null, unsubscribed_at: string|null, unsubscribed_by_contact: bool, suppression: string|null}
     */
    private static function describe(Contact $contact): array
    {
        return [
            'id' => $contact->id,
            'email' => $contact->email,
            'created_at' => $contact->created_at?->toIso8601String(),
            'unsubscribed_at' => $contact->unsubscribed_at?->toIso8601String(),
            'unsubscribed_by_contact' => (bool) $contact->unsubscribed_by_contact,
            'suppression' => $contact->suppression()?->reason,
        ];
    }
}

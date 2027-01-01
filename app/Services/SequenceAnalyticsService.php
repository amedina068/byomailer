<?php

namespace App\Services;

use App\Models\ContactMail;
use App\Models\ContactMailClick;
use App\Models\Sequence;
use App\Models\SequenceStep;
use App\Support\ContactLinkMask;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * @phpstan-type MailMetrics array{total: int, sent: int, delivered: int, pending: int, skipped: int, opened: int, bounced: int, unsubscribed: int, complained: int, delivery_rate: float|null, open_rate: float|null, unsubscribe_rate: float|null}
 */
class SequenceAnalyticsService
{
    /**
     * The conditions of the mail counts. A contact has one mail for each step
     * (`contact_mailable_unique`), so for one step a count of mails is also a
     * count of contacts.
     */
    private const MAIL_COUNTS = [
        'sent' => 'sent_at IS NOT NULL OR delivered_at IS NOT NULL',
        'delivered' => 'delivered_at IS NOT NULL',
        'pending' => "status = 'pending'",
        'skipped' => "status = 'skipped'",
        'opened' => 'opened_at IS NOT NULL',
        'clicked' => 'clicked_at IS NOT NULL',
        'bounced' => 'bounced_at IS NOT NULL',
        'unsubscribed' => 'unsubscribed_at IS NOT NULL',
        'complained' => 'complained_at IS NOT NULL',
    ];

    /**
     * All the statistics of the sequence page. The page needs counts for each
     * step and for each contact, so this method reads the mails two times.
     *
     * The sequence must be loaded with its `steps` and a `contacts_count`.
     *
     * @return array{
     *   sequence: array{contacts: int, completed: int, unsubscribed: int, clicked: int},
     *   steps: array<int, array{contacts: int, unsubscribed: int, clicked: int}>,
     *   sequenceMails: MailMetrics,
     *   stepMails: array<int, MailMetrics>
     * }
     */
    public function pageStats(Sequence $sequence): array
    {
        $stepIds = $this->stepIds($sequence->steps);
        $mailCounts = $this->mailCountsByStep($stepIds);
        $contacts = $this->contactsByLastStep($sequence->id, $stepIds);

        return [
            'sequence' => [
                'contacts' => (int) $sequence->contacts_count,
                'completed' => $this->countCompletedContacts($sequence->id),
                'unsubscribed' => (int) $contacts->sum('unsubscribed'),
                'clicked' => (int) $contacts->sum('clicked'),
            ],
            'steps' => $stepIds->mapWithKeys(fn (int $stepId, int $position): array => [$stepId => [
                'contacts' => (int) ($contacts[$position]->contacts ?? 0),
                'unsubscribed' => (int) ($mailCounts[$stepId]->unsubscribed ?? 0),
                'clicked' => (int) ($mailCounts[$stepId]->clicked ?? 0),
            ]])->all(),
            'sequenceMails' => $this->buildMetrics($this->sumOfSteps($mailCounts)),
            'stepMails' => $stepIds
                ->mapWithKeys(fn (int $stepId): array => [$stepId => $this->buildMetrics($mailCounts[$stepId] ?? null)])
                ->all(),
        ];
    }

    /**
     * @return array{contacts: int, completed: int, unsubscribed: int, clicked: int}
     */
    public function sequenceStats(Sequence $sequence): array
    {
        $stepIds = $this->stepIds($sequence->steps);
        $contacts = $stepIds->isEmpty() ? null : $this->stepMails($stepIds)
            ->selectRaw('COUNT(DISTINCT CASE WHEN unsubscribed_at IS NOT NULL THEN contact_id END) as unsubscribed')
            ->selectRaw('COUNT(DISTINCT CASE WHEN clicked_at IS NOT NULL THEN contact_id END) as clicked')
            ->first();

        return [
            'contacts' => (int) ($sequence->contacts_count),
            'completed' => $this->countCompletedContacts($sequence->id),
            'unsubscribed' => (int) ($contacts->unsubscribed ?? 0),
            'clicked' => (int) ($contacts->clicked ?? 0),
        ];
    }

    /**
     * Contacts who have finished the sequence: they received or skipped the
     * final step, or they left it when they stopped matching its filters.
     */
    public function countCompletedContacts(int $sequenceId): int
    {
        return (int) DB::table('contact_sequence')
            ->where('sequence_id', $sequenceId)
            ->whereNotNull('completed_at')
            ->count();
    }

    /**
     * @return array{contacts: int, unsubscribed: int, clicked: int}
     */
    public function statsForStep(SequenceStep $step): array
    {
        $row = ContactMail::query()
            ->exclusiveToStep($step)
            ->selectRaw('COUNT(DISTINCT contact_id) as total_contacts')
            ->selectRaw('COUNT(DISTINCT CASE WHEN unsubscribed_at IS NOT NULL THEN contact_id END) as unsubscribed_contacts')
            ->selectRaw('COUNT(DISTINCT CASE WHEN clicked_at IS NOT NULL THEN contact_id END) as clicked_contacts')
            ->first();

        return [
            'contacts' => (int) ($row->total_contacts ?? 0),
            'unsubscribed' => (int) ($row->unsubscribed_contacts ?? 0),
            'clicked' => (int) ($row->clicked_contacts ?? 0),
        ];
    }

    /**
     * @return MailMetrics
     */
    public function mailMetricsForSequence(Sequence $sequence): array
    {
        return $this->buildMetrics($this->sumOfSteps($this->mailCountsByStep($this->stepIds($sequence->steps))));
    }

    /**
     * @return MailMetrics
     */
    public function mailMetricsForStep(SequenceStep $step): array
    {
        return $this->buildMetrics($this->mailCountsByStep($this->stepIds(collect([$step])))->first());
    }

    /**
     * The mail counts of each step, by step id. A step with no mails is not in
     * the result.
     *
     * @param  Collection<int, int>  $stepIds
     * @return Collection<array-key, stdClass>
     */
    private function mailCountsByStep(Collection $stepIds): Collection
    {
        if ($stepIds->isEmpty()) {
            return collect();
        }

        $query = $this->stepMails($stepIds)
            ->selectRaw('mailable_id as step_id')
            ->selectRaw('COUNT(*) as total')
            ->groupBy('mailable_id');

        foreach (self::MAIL_COUNTS as $name => $condition) {
            $query->selectRaw("SUM(CASE WHEN {$condition} THEN 1 ELSE 0 END) as {$name}");
        }

        return $query->get()->keyBy('step_id');
    }

    /**
     * The contacts by the last step that they reached, as its position in
     * `$stepIds`. `contacts` leaves out the contacts that finished the sequence. Each
     * contact is in one step only, so a sum over the steps counts it one time.
     *
     * @param  Collection<int, int>  $stepIds  The ids in the order of the steps
     * @return Collection<array-key, stdClass>
     */
    private function contactsByLastStep(int $sequenceId, Collection $stepIds): Collection
    {
        if ($stepIds->isEmpty()) {
            return collect();
        }

        $position = 'CASE mailable_id '.str_repeat('WHEN ? THEN ? ', $stepIds->count()).'END';
        $contacts = $this->stepMails($stepIds)
            ->select('contact_id')
            ->selectRaw("MAX({$position}) as last_position", $stepIds->flatMap(fn (int $id, int $index): array => [$id, $index])->all())
            ->selectRaw('MAX(CASE WHEN unsubscribed_at IS NOT NULL THEN 1 ELSE 0 END) as unsubscribed')
            ->selectRaw('MAX(CASE WHEN clicked_at IS NOT NULL THEN 1 ELSE 0 END) as clicked')
            ->groupBy('contact_id');

        return DB::query()
            ->fromSub($contacts, 'reached')
            ->leftJoin('contact_sequence', fn (JoinClause $join) => $join
                ->on('contact_sequence.contact_id', '=', 'reached.contact_id')
                ->where('contact_sequence.sequence_id', $sequenceId))
            ->select('last_position')
            ->selectRaw('SUM(CASE WHEN contact_sequence.completed_at IS NULL THEN 1 ELSE 0 END) as contacts')
            ->selectRaw('SUM(unsubscribed) as unsubscribed')
            ->selectRaw('SUM(clicked) as clicked')
            ->groupBy('last_position')
            ->get()
            ->keyBy('last_position');
    }

    /**
     * The mails of the steps, for the current tenant only.
     *
     * @param  Collection<int, int>  $stepIds
     */
    private function stepMails(Collection $stepIds): QueryBuilder
    {
        return ContactMail::query()
            ->where('mailable_type', SequenceStep::class)
            ->whereIn('mailable_id', $stepIds)
            ->toBase();
    }

    /**
     * @param  Collection<array-key, stdClass>  $mailCounts
     */
    private function sumOfSteps(Collection $mailCounts): stdClass
    {
        return (object) collect(['total', ...array_keys(self::MAIL_COUNTS)])
            ->mapWithKeys(fn (string $name): array => [$name => $mailCounts->sum($name)])
            ->all();
    }

    /**
     * @return MailMetrics
     */
    private function buildMetrics(?stdClass $counts): array
    {
        $count = fn (string $name): int => (int) ($counts->{$name} ?? 0);
        $sent = $count('sent');
        $rate = fn (int $part): ?float => $sent > 0 ? round(($part / $sent) * 100, 1) : null;

        return [
            'total' => $count('total'),
            'sent' => $sent,
            'delivered' => $count('delivered'),
            'pending' => $count('pending'),
            'skipped' => $count('skipped'),
            'opened' => $count('opened'),
            'bounced' => $count('bounced'),
            'unsubscribed' => $count('unsubscribed'),
            'complained' => $count('complained'),
            'delivery_rate' => $rate($count('delivered')),
            'open_rate' => $rate($count('opened')),
            'unsubscribe_rate' => $rate($count('unsubscribed')),
        ];
    }

    /**
     * @param  Collection<int, int>  $contactIds
     * @param  Collection<int, int>  $stepIds
     * @param  (Closure(Builder<ContactMailClick>): mixed)|null  $clickConstraint  Keeps only the clicks on one link.
     * @return array<int, array<int, array{url: string|null, clicked_at: string|null}>>
     */
    public function contactClicks(Collection $contactIds, Collection $stepIds, ?Closure $clickConstraint = null): array
    {
        if ($contactIds->isEmpty() || $stepIds->isEmpty()) {
            return [];
        }

        $contactMailIds = ContactMail::query()
            ->where('mailable_type', SequenceStep::class)
            ->whereIn('mailable_id', $stepIds)
            ->whereIn('contact_id', $contactIds)
            ->pluck('id');

        if ($contactMailIds->isEmpty()) {
            return [];
        }

        return ContactMailClick::query()
            ->whereIn('contact_id', $contactIds)
            ->whereIn('contact_mail_id', $contactMailIds)
            ->when($clickConstraint, fn (Builder $query) => $clickConstraint($query))
            ->orderByDesc('clicked_at')
            ->get()
            ->groupBy('contact_id')
            ->map(function ($clicks) {
                return $clicks->map(function (ContactMailClick $click): array {
                    return [
                        'url' => $click->link === null ? null : ContactLinkMask::text($click->link),
                        'clicked_at' => optional($click->clicked_at)->toIso8601String(),
                    ];
                })->values()->all();
            })->all();
    }

    /**
     * @param  Collection<int, SequenceStep>  $steps
     * @return Collection<int, int>
     */
    private function stepIds(Collection $steps): Collection
    {
        return $steps->pluck('id')->filter()->values();
    }
}

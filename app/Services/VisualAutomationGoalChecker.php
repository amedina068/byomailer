<?php

namespace App\Services;

use App\Enums\EnrollmentExitReason;
use App\Models\Contact;
use App\Models\VisualAutomation;
use App\Support\VisualAutomationGoalRules;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

/**
 * Checks the goals and the exit conditions of a visual automation. Each rule
 * is an EXISTS lookup on the pivot table of the contact, on its unique
 * (contact_id, record id) index. The check of one contact and the scan of the
 * cron build the same lookups, so they match the same contacts.
 */
class VisualAutomationGoalChecker
{
    /**
     * The pivot table and the record column of each rule type.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const PIVOTS = [
        'has_tag' => ['contact_tag', 'tag_id'],
        'in_list' => ['contact_list', 'list_id'],
        'subscribed_to_topic' => ['contact_topic', 'topic_id'],
        'in_sequence' => ['contact_sequence', 'sequence_id'],
    ];

    /**
     * The number of enrollment ids that the scan reads in one query.
     */
    private const ID_CHUNK = 1000;

    /**
     * Why the contact must leave the automation now, or null. A goal wins
     * over an exit condition. An automation with no rules runs no query.
     */
    public function exitReason(VisualAutomation $automation, Contact $contact): ?EnrollmentExitReason
    {
        foreach (VisualAutomationGoalRules::REASONS as $key => $reason) {
            $rules = VisualAutomationGoalRules::rulesOf($automation->workflow, $key);

            if ($rules === []) {
                continue;
            }

            $meets = DB::table('contacts')
                ->where('contacts.id', $contact->id)
                ->where(fn (Builder $query) => $this->whereMeetsAnyRule($query, 'contacts.id', $rules))
                ->exists();

            if ($meets) {
                return $reason;
            }
        }

        return null;
    }

    /**
     * The ids of the active enrollments of each live automation whose contact
     * meets a goal or an exit condition, for every client. A contact in a
     * long delay or in a sequence wait has no due step, so the cron finds it
     * here. The engine checks each one again in the tenant of the automation.
     *
     * @return LazyCollection<int, int>
     */
    public function enrollmentIdsToEnd(): LazyCollection
    {
        return LazyCollection::make(function () {
            $automations = VisualAutomation::withoutGlobalScopes()
                ->live()
                ->where(fn ($query) => $query
                    ->whereJsonLength('workflow->goals', '>', 0)
                    ->orWhereJsonLength('workflow->exit_conditions', '>', 0))
                ->orderBy('id')
                ->get(['id', 'workflow']);

            foreach ($automations as $automation) {
                $rules = VisualAutomationGoalRules::steps($automation->workflow);

                if ($rules === []) {
                    continue;
                }

                yield from DB::table('visual_automation_enrollments')
                    ->where('visual_automation_id', $automation->id)
                    ->whereNotNull('active_contact_id')
                    ->where(fn (Builder $query) => $this->whereMeetsAnyRule($query, 'visual_automation_enrollments.active_contact_id', $rules))
                    ->select('id')
                    ->lazyById(self::ID_CHUNK)
                    ->map(fn (object $row): int => (int) $row->id);
            }
        });
    }

    /**
     * Match the rows whose contact meets one of the rules. A topic counts
     * only while the contact is subscribed to it.
     *
     * @param  list<array{type: string, value: int}>  $rules
     */
    private function whereMeetsAnyRule(Builder $query, string $contactColumn, array $rules): void
    {
        foreach ($rules as $rule) {
            [$table, $column] = self::PIVOTS[$rule['type']];

            $query->orWhereExists(fn (Builder $pivot) => $pivot
                ->selectRaw('1')
                ->from($table)
                ->whereColumn("{$table}.contact_id", $contactColumn)
                ->where("{$table}.{$column}", $rule['value'])
                ->when($rule['type'] === 'subscribed_to_topic', fn (Builder $topic) => $topic->whereNull("{$table}.unsubscribed_at")));
        }
    }
}

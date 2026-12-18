<?php

namespace App\Services;

use App\Models\ContactMail;
use App\Models\VisualAutomation;
use App\Models\VisualAutomationContactStep;

/**
 * The mail numbers of each send_email node of a visual automation.
 *
 * Each number counts distinct contacts, like the other numbers of the
 * automation report. A contact that entered the automation again has one
 * mail for each enrollment, but counts one time.
 *
 * @phpstan-type EmailStats array{sent: int, delivered: int, opened: int, clicked: int, bounced: int, unsubscribed: int, failed: int}
 */
class VisualAutomationEmailStats
{
    /**
     * The timestamp column of each number. `failed` reads the status.
     */
    private const COLUMNS = [
        'sent' => 'sent_at',
        'delivered' => 'delivered_at',
        'opened' => 'opened_at',
        'clicked' => 'clicked_at',
        'bounced' => 'bounced_at',
        'unsubscribed' => 'unsubscribed_at',
    ];

    /**
     * The numbers by node id. A node with no mail has no entry.
     *
     * @return array<string, EmailStats>
     */
    public function forAutomation(VisualAutomation $automation): array
    {
        $selects = ['steps.node_id'];

        foreach (self::COLUMNS as $name => $column) {
            $selects[] = "count(distinct case when contact_mails.{$column} is not null then contact_mails.contact_id end) as {$name}";
        }

        $selects[] = "count(distinct case when contact_mails.status = 'failed' then contact_mails.contact_id end) as failed";

        return ContactMail::withoutGlobalScopes()
            ->join('visual_automation_contact_steps as steps', 'steps.id', '=', 'contact_mails.mailable_id')
            ->join('visual_automation_enrollments as enrollments', 'enrollments.id', '=', 'steps.enrollment_id')
            ->where('contact_mails.client_id', $automation->client_id)
            ->where('contact_mails.mailable_type', VisualAutomationContactStep::class)
            ->where('enrollments.visual_automation_id', $automation->id)
            ->groupBy('steps.node_id')
            ->orderBy('steps.node_id')
            ->selectRaw(implode(', ', $selects))
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $row): array => [(string) $row->node_id => self::numbers($row)])
            ->all();
    }

    /**
     * The numbers of a node with no mail.
     *
     * @return EmailStats
     */
    public static function empty(): array
    {
        return ['sent' => 0, 'delivered' => 0, 'opened' => 0, 'clicked' => 0, 'bounced' => 0, 'unsubscribed' => 0, 'failed' => 0];
    }

    /**
     * @return EmailStats
     */
    private static function numbers(object $row): array
    {
        $numbers = self::empty();

        foreach (array_keys($numbers) as $name) {
            $numbers[$name] = (int) ($row->{$name} ?? 0);
        }

        return $numbers;
    }
}

<?php

namespace App\Support;

use App\Models\Contact;
use App\Models\VisualAutomation;
use App\Models\VisualAutomationEnrollment;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * The re-entry setting of a visual automation. It controls if a contact can
 * enter the automation again after an earlier enrollment.
 *
 * - `never`: the contact enters one time only. This is the default.
 * - `after_exit`: the contact can enter again after the earlier enrollment
 *   ended, and after `reentry_wait_days` days since that end.
 *
 * A contact never has two active enrollments in one automation. The unique
 * index on `(visual_automation_id, active_contact_id)` makes sure of this.
 */
class VisualAutomationReentry
{
    public const NEVER = 'never';

    public const AFTER_EXIT = 'after_exit';

    public const MODES = [self::NEVER, self::AFTER_EXIT];

    public const MAX_WAIT_DAYS = 365;

    public const MODE_MESSAGE = 'Select "Only one time" or "Again after the contact leaves" for re-entry.';

    public const WAIT_MESSAGE = 'Enter a wait time from 0 to '.self::MAX_WAIT_DAYS.' days.';

    /**
     * The fields are optional. A request without them keeps the stored setting.
     *
     * @return array<string, array<mixed>>
     */
    public static function rules(): array
    {
        return [
            'reentry' => ['sometimes', 'required', 'string', Rule::in(self::MODES)],
            'reentry_wait_days' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:'.self::MAX_WAIT_DAYS],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'reentry.required' => self::MODE_MESSAGE,
            'reentry.string' => self::MODE_MESSAGE,
            'reentry.in' => self::MODE_MESSAGE,
            'reentry_wait_days.integer' => self::WAIT_MESSAGE,
            'reentry_wait_days.min' => self::WAIT_MESSAGE,
            'reentry_wait_days.max' => self::WAIT_MESSAGE,
        ];
    }

    /**
     * The setting fields of validated request data. The wait time has no
     * meaning for `never`, so it is cleared.
     *
     * @param  array<string, mixed>  $data
     * @return array{reentry?: string, reentry_wait_days?: int|null}
     */
    public static function attributes(array $data): array
    {
        $attributes = array_intersect_key($data, array_flip(['reentry', 'reentry_wait_days']));

        if (($attributes['reentry'] ?? null) === self::NEVER) {
            $attributes['reentry_wait_days'] = null;
        }

        return $attributes;
    }

    /**
     * Whether an earlier enrollment of the contact stops a new enrollment.
     * The check reads the enrollments in one query. Two workers can pass the
     * check at the same time, so the unique index stops the second active
     * enrollment.
     */
    public function blocksEnrollment(VisualAutomation $automation, Contact $contact): bool
    {
        $earlier = VisualAutomationEnrollment::query()
            ->where('visual_automation_id', $automation->id)
            ->where('contact_id', $contact->id);

        if ($automation->reentry !== self::AFTER_EXIT) {
            return $earlier->exists();
        }

        $summary = $earlier
            ->selectRaw('count(active_contact_id) as active_count, max(completed_at) as last_ended_at')
            ->toBase()
            ->first();

        if ((int) ($summary->active_count ?? 0) > 0) {
            return true;
        }

        $waitDays = (int) $automation->reentry_wait_days;

        if ($waitDays === 0 || ($summary->last_ended_at ?? null) === null) {
            return false;
        }

        return Carbon::parse($summary->last_ended_at)->addDays($waitDays)->isFuture();
    }
}

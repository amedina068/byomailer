<?php

namespace App\Support;

use App\Models\VisualAutomation;
use App\Models\VisualAutomationContactStep;
use App\Models\VisualAutomationEmail;
use App\Models\VisualAutomationEnrollment;
use Illuminate\Support\Str;

/**
 * The UTM parameters of the email of a send_email step. The rules are the
 * rules of a sequence email:
 *
 * - `utm_medium` is `mail`.
 * - `utm_source` is the slug of the subject, or `automation-email`.
 * - `utm_campaign` is the slug of the automation name, or `automation`.
 * - `utm_content` is the id of the send_email node, for example
 *   `action-1a2b3c4d5e6f`. It identifies the step in the automation.
 *
 * A link that already sets a UTM parameter keeps its own value.
 */
class VisualAutomationUtmParameters
{
    /**
     * The parameters of a sent email (the contact step is the mailable) or
     * of a test copy (the email record is the mailable). The automation must
     * belong to the client of the mail. If it does not, the result is empty.
     *
     * @return array<string, string>
     */
    public static function for(VisualAutomationContactStep|VisualAutomationEmail $mailable, int $clientId, ?string $subject): array
    {
        $automationId = $mailable instanceof VisualAutomationEmail
            ? $mailable->visual_automation_id
            : VisualAutomationEnrollment::query()->whereKey($mailable->enrollment_id)->value('visual_automation_id');

        $automation = VisualAutomation::withoutGlobalScopes()
            ->where('client_id', $clientId)
            ->find($automationId);

        if ($automation === null) {
            return [];
        }

        return [
            'utm_medium' => 'mail',
            'utm_source' => Str::slug(trim($subject ?? '')) ?: 'automation-email',
            'utm_campaign' => Str::slug(trim($automation->name)) ?: 'automation',
            'utm_content' => Str::slug((string) $mailable->node_id) ?: 'send-email',
        ];
    }
}

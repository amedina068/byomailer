<?php

namespace App\Actions;

use App\Models\EmailIdentity;
use App\Models\Message;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Models\VisualAutomationEmail;
use App\Support\ContentSlot;
use App\Support\HtmlToText;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SaveVisualAutomationEmail
{
    public const MAX_NODE_ID_LENGTH = 255;

    /**
     * Create or change the email of a send_email node. A field that is not
     * in the array keeps its value. The `html_content` value is the complete
     * HTML, with the template around the content slot when the email has a
     * template.
     *
     * The node does not have to be in the saved workflow yet, so the builder
     * can write the email of a new node before it saves the workflow. The
     * automation row is locked, and a live automation is not changed, like
     * a save of the workflow (UpdateVisualAutomation).
     *
     * @param  array{subject?: ?string, preview_text?: ?string, email_identity_id?: ?int, html_content?: ?string, email_template_id?: ?int}  $changes
     *
     * @throws ValidationException
     */
    public function handle(User $user, VisualAutomation $automation, string $nodeId, array $changes): VisualAutomationEmail
    {
        return DB::transaction(function () use ($user, $automation, $nodeId, $changes): VisualAutomationEmail {
            $locked = VisualAutomation::query()->lockForUpdate()->findOrFail($automation->id);

            if ($locked->status === VisualAutomation::STATUS_LIVE) {
                throw ValidationException::withMessages(['email' => UpdateVisualAutomation::LIVE_MESSAGE]);
            }

            $email = VisualAutomationEmail::query()->firstOrCreate(
                ['visual_automation_id' => $locked->id, 'node_id' => $nodeId],
                ['client_id' => $locked->client_id],
            );

            $message = $email->message ?? new Message([
                'user_id' => $user->id,
                'client_id' => $locked->client_id,
                'html_content' => '',
                'text_content' => '',
            ]);

            $message->fill($this->messageChanges($changes));
            $email->message()->save($message);

            return $email->setRelation('message', $message->load('emailIdentity'));
        });
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function messageChanges(array $changes): array
    {
        $messageChanges = array_intersect_key($changes, array_flip(['subject', 'preview_text']));

        if (array_key_exists('email_identity_id', $changes)) {
            $identity = $changes['email_identity_id'] === null
                ? null
                : EmailIdentity::query()->findOrFail($changes['email_identity_id']);

            $messageChanges['email_identity_id'] = $identity?->id;
            $messageChanges['from_email'] = $identity?->email;
            $messageChanges['from_name'] = $identity?->name;
        }

        if (array_key_exists('html_content', $changes)) {
            $html = $changes['html_content'] ?? '';
            $templateId = $changes['email_template_id'] ?? null;

            $messageChanges['html_content'] = $html;
            $messageChanges['text_content'] = HtmlToText::convert(ContentSlot::unwrap($html));
            $messageChanges['email_template_id'] = $templateId;
            $messageChanges['template_slot_content'] = $templateId ? ContentSlot::extract($html) : null;
        }

        return $messageChanges;
    }
}

<?php

namespace App\Services;

use App\Jobs\SendVisualAutomationWebhookJob;
use App\Models\Contact;
use App\Models\Sequence;
use App\Models\VisualAutomation;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use stdClass;
use Throwable;

/**
 * The visual automation actions that change one contact or send its data:
 * webhook, set_attribute and remove_from_sequence. The engine runs them and
 * then continues the workflow.
 */
class VisualAutomationActions
{
    public const TYPES = ['webhook', 'set_attribute', 'remove_from_sequence'];

    public function __construct(
        private readonly ContactMembership $membership,
        private readonly SequenceStepScheduler $scheduler,
    ) {}

    /**
     * Run the action. Returns false when the settings of the node are not
     * complete, so the engine skips the step.
     *
     * @param  array<string, mixed>  $node
     */
    public function run(string $actionType, VisualAutomation $automation, Contact $contact, array $node): bool
    {
        $data = is_array($node['data'] ?? null) ? $node['data'] : [];

        return match ($actionType) {
            'webhook' => $this->sendWebhook($automation, $contact, (string) $node['id'], $data['url'] ?? null),
            'set_attribute' => $this->setAttribute($automation, $contact, $data['attribute_key'] ?? null, $data['attribute_value'] ?? null),
            'remove_from_sequence' => $this->removeFromSequence($contact, $data['value'] ?? null),
            default => true,
        };
    }

    /**
     * Queue the delivery. The job checks the address again and sends the
     * request. The step does not wait for the delivery. A sync queue runs
     * the job at once and throws its error here, so the error is caught.
     */
    private function sendWebhook(VisualAutomation $automation, Contact $contact, string $nodeId, mixed $url): bool
    {
        if (! is_string($url) || $url === '') {
            return false;
        }

        $deliveryId = (string) Str::uuid();

        try {
            SendVisualAutomationWebhookJob::dispatch(
                $automation->id,
                $nodeId,
                $contact->id,
                $url,
                $this->webhookPayload($automation, $contact, $nodeId),
                $deliveryId,
            );
        } catch (Throwable $exception) {
            Log::warning('A visual automation webhook failed.', [
                'visual_automation_id' => $automation->id,
                'node_id' => $nodeId,
                'contact_id' => $contact->id,
                'delivery_id' => $deliveryId,
                'reason' => SendVisualAutomationWebhookJob::failureReason($exception),
            ]);
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    private function webhookPayload(VisualAutomation $automation, Contact $contact, string $nodeId): array
    {
        return [
            'event' => SendVisualAutomationWebhookJob::EVENT,
            'automation' => ['id' => $automation->id, 'name' => $automation->name],
            'node_id' => $nodeId,
            'contact' => [
                'id' => $contact->id,
                'uuid' => $contact->uuid,
                'email' => $contact->email,
                'name' => $contact->name,
                'attributes' => $contact->extra_attributes ?: new stdClass,
            ],
            'occurred_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Save the attribute through the same path as a manual edit, so the
     * attribute change runs the automations that watch it.
     */
    private function setAttribute(VisualAutomation $automation, Contact $contact, mixed $key, mixed $value): bool
    {
        $key = is_string($key) ? trim($key) : '';

        if ($key === '' || ! is_scalar($value)) {
            return false;
        }

        $this->membership->persist($automation->user, $contact, [
            'extra_attributes' => [$key => (string) $value],
        ]);

        return true;
    }

    /**
     * The contact finishes the sequence: its pending mails are skipped, and
     * the "sequence finished" automations run.
     */
    private function removeFromSequence(Contact $contact, mixed $sequenceId): bool
    {
        $sequence = is_numeric($sequenceId)
            ? Sequence::withoutGlobalScopes()->where('client_id', $contact->client_id)->find((int) $sequenceId)
            : null;

        if (! $sequence) {
            return false;
        }

        $this->scheduler->exitSequence($contact, $sequence, SequenceStepScheduler::AUTOMATION_EXIT_REASON);

        return true;
    }
}

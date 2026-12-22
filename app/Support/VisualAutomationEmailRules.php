<?php

namespace App\Support;

use App\Models\VisualAutomation;
use App\Models\VisualAutomationEmail;
use App\Services\SendableContentCheck;
use Illuminate\Contracts\Validation\Validator;

/**
 * The rules of the send_email node of a visual automation.
 *
 * A save accepts a node with no email, so a new automation can get the node
 * before the user writes the email. A node with an email must point to an
 * email of the same client, of the same automation and of the same node.
 * The activation also needs the email, a subject, a body and a verified
 * sender of the client.
 */
class VisualAutomationEmailRules
{
    public const KIND = 'send_email';

    public const NOT_FOUND_MESSAGE = 'The email of this step is deleted or belongs to another step. Write the email of this step again.';

    public const NO_EMAIL_MESSAGE = 'Write the email of this step.';

    public const SENDER_MESSAGE = 'Select a verified sender for the email of this step.';

    public function __construct(private readonly SendableContentCheck $sendableContentCheck) {}

    public static function handles(?string $kind): bool
    {
        return $kind === self::KIND;
    }

    /**
     * Each email of a send_email node must belong to the client, to the
     * automation and to the node. A new automation has no id, so its nodes
     * cannot have an email yet.
     *
     * @param  array<int|string, array<mixed>>  $nodes
     */
    public static function validate(Validator $validator, array $nodes, int $clientId, ?int $automationId): void
    {
        foreach (self::emailNodes($nodes) as $index => $node) {
            $value = data_get($node, 'data.value');

            if ($value === null) {
                continue;
            }

            $belongs = is_numeric($value) && $automationId !== null && VisualAutomationEmail::withoutGlobalScopes()
                ->whereKey((int) $value)
                ->where('client_id', $clientId)
                ->where('visual_automation_id', $automationId)
                ->where('node_id', (string) ($node['id'] ?? ''))
                ->exists();

            if (! $belongs) {
                $validator->errors()->add("workflow.nodes.{$index}.data.value", self::NOT_FOUND_MESSAGE);
            }
        }
    }

    /**
     * The problems that stop the automation from going live, for example
     * "Step 2 (Action): Add a subject before you send." A node whose email
     * does not belong to it already has a problem from validate().
     *
     * @return list<string>
     */
    public function activationProblems(VisualAutomation $automation): array
    {
        $nodes = self::emailNodes(array_values(array_filter($automation->workflow['nodes'] ?? [], is_array(...))));
        $emails = VisualAutomationEmail::withoutGlobalScopes()
            ->with(['message' => fn ($query) => $query->withoutGlobalScopes()->with(['emailIdentity' => fn ($identity) => $identity->withoutGlobalScopes()])])
            ->where('visual_automation_id', $automation->id)
            ->where('client_id', $automation->client_id)
            ->get()
            ->keyBy('node_id');

        $problems = [];

        foreach ($nodes as $index => $node) {
            $email = $emails->get((string) ($node['id'] ?? ''));

            foreach ($this->emailProblems(data_get($node, 'data.value'), $email, $automation->client_id) as $problem) {
                $problems[] = 'Step '.($index + 1).' (Action): '.$problem;
            }
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private function emailProblems(mixed $value, ?VisualAutomationEmail $email, int $clientId): array
    {
        if ($value === null) {
            return [self::NO_EMAIL_MESSAGE];
        }

        if ($email === null || (int) $value !== $email->id) {
            return [];
        }

        $message = $email->message;
        $identity = $message?->emailIdentity;
        $problems = array_values($this->sendableContentCheck->problems($message));

        if ($identity === null || (int) $identity->client_id !== $clientId || ! $identity->isVerified()) {
            $problems[] = self::SENDER_MESSAGE;
        }

        return $problems;
    }

    /**
     * The send_email nodes, with their index in the workflow.
     *
     * @param  array<int|string, array<mixed>>  $nodes
     * @return array<int|string, array<mixed>>
     */
    private static function emailNodes(array $nodes): array
    {
        return array_filter($nodes, fn (array $node): bool => self::handles(VisualAutomationWorkflowValidator::kindOf($node)));
    }
}

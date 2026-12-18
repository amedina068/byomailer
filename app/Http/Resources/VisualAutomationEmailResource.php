<?php

namespace App\Http\Resources;

use App\Models\VisualAutomationEmail;
use App\Services\VisualAutomationEmailStats;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The email of a send_email node, with the numbers of the node.
 *
 * @mixin VisualAutomationEmail
 *
 * @phpstan-import-type EmailStats from VisualAutomationEmailStats
 */
class VisualAutomationEmailResource extends JsonResource
{
    /**
     * @var array<string, EmailStats>
     */
    private array $stats = [];

    /**
     * @param  array<string, EmailStats>  $stats  The numbers by node id.
     */
    public function withStats(array $stats): static
    {
        $this->stats = $stats;

        return $this;
    }

    /**
     * @return array{id: int, node_id: string, subject: string|null, preview_text: string|null, html_content: string|null, template_slot_content: string|null, email_identity_id: int|null, email_template_id: int|null, sender: array{email: string, name: string|null, verified: bool}|null, stats: array{sent: int, delivered: int, opened: int, clicked: int, bounced: int, unsubscribed: int, failed: int}}
     */
    public function toArray(Request $request): array
    {
        $message = $this->message;
        $identity = $message?->emailIdentity;

        return [
            'id' => $this->id,
            'node_id' => $this->node_id,
            'subject' => $message?->subject,
            'preview_text' => $message?->preview_text,
            'html_content' => $message?->html_content,
            'template_slot_content' => $message?->template_slot_content,
            'email_identity_id' => $message?->email_identity_id,
            'email_template_id' => $message?->email_template_id,
            'sender' => $identity === null ? null : [
                'email' => $identity->email,
                'name' => $identity->name,
                'verified' => $identity->isVerified(),
            ],
            'stats' => $this->nodeStats(),
        ];
    }

    /**
     * @return array{sent: int, delivered: int, opened: int, clicked: int, bounced: int, unsubscribed: int, failed: int}
     */
    private function nodeStats(): array
    {
        return $this->stats[$this->node_id] ?? VisualAutomationEmailStats::empty();
    }
}

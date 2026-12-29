<?php

namespace App\Http\Resources;

use App\Models\Newsletter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of the newsletter list. It has no body and no metrics.
 *
 * @mixin Newsletter
 */
class NewsletterSummaryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'subject' => $this->message?->subject,
            'status' => $this->status->value,
            'scheduled_at' => $this->scheduled_at,
            'sent_at' => $this->sent_at,
            'ab_test_enabled' => $this->ab_test_enabled,
            'project_ids' => $this->projects->pluck('id')->all(),
        ];
    }
}

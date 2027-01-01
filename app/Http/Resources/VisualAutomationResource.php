<?php

namespace App\Http\Resources;

use App\Models\VisualAutomation;
use App\Support\VisualAutomationReentry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin VisualAutomation
 */
class VisualAutomationResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'status' => $this->status,
            /** @var array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>, goals?: list<array{type: 'has_tag'|'in_list'|'subscribed_to_topic'|'in_sequence', value: int}>|null, exit_conditions?: list<array{type: 'has_tag'|'in_list'|'subscribed_to_topic'|'in_sequence', value: int}>|null} */
            'workflow' => $this->workflow,
            /** @var 'never'|'after_exit' */
            'reentry' => $this->reentry ?? VisualAutomationReentry::NEVER,
            'reentry_wait_days' => $this->reentry_wait_days,
            /** @var int */
            'enrollments_count' => $this->when(isset($this->enrollments_count), fn () => $this->enrollments_count, 0),
            'active_enrollments_count' => $this->whenCounted('active_enrollments'),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            /** @var list<int> */
            'project_ids' => $this->whenLoaded('projects', fn () => $this->projects->pluck('id')->all()),
        ];
    }
}

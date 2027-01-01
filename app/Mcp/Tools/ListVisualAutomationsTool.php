<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\HandlesVisualAutomations;
use App\Models\VisualAutomation;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('List the visual automations (workflow automations built on the dashboard canvas) of the authenticated account, newest first. Each item has its id, name, status (draft or live), enrolled_count (all contacts that entered it), active_count (contacts in it now) and project_ids. To read the next page, send next_before_id from the result as before_id. Use the id with visual-automation-details, update-visual-automation or set-visual-automation-status.')]
class ListVisualAutomationsTool extends Tool
{
    use HandlesVisualAutomations;

    protected string $name = 'list-visual-automations';

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'status' => ['sometimes', Rule::in([VisualAutomation::STATUS_DRAFT, VisualAutomation::STATUS_LIVE])],
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'before_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        $search = trim((string) ($validated['search'] ?? ''));
        $limit = (int) ($validated['limit'] ?? 25);

        $automations = $this->visualAutomationQuery()
            ->when(isset($validated['status']), fn ($query) => $query->where('status', $validated['status']))
            ->when($search !== '', fn ($query) => $query->where('name', 'like', "%{$search}%"))
            ->when(isset($validated['before_id']), fn ($query) => $query->where('id', '<', $validated['before_id']))
            ->orderByDesc('id')
            ->limit($limit + 1)
            ->get();

        $hasMore = $automations->count() > $limit;
        $page = $automations->take($limit);

        return Response::structured([
            'visual_automations' => $page->map(fn (VisualAutomation $automation): array => $this->formatVisualAutomation($automation))->values()->all(),
            'count' => $page->count(),
            'has_more' => $hasMore,
            'next_before_id' => $hasMore ? $page->last()?->id : null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()
                ->enum([VisualAutomation::STATUS_DRAFT, VisualAutomation::STATUS_LIVE])
                ->description('Optional filter: "draft" or "live".'),
            'search' => $schema->string()
                ->description('Optional case-insensitive search against the name.'),
            'limit' => $schema->integer()
                ->description('Maximum number of visual automations to return (1-100, default 25).'),
            'before_id' => $schema->integer()
                ->description('Return only visual automations with an id below this value. Send next_before_id from the previous page.'),
        ];
    }
}

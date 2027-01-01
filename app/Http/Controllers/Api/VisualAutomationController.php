<?php

namespace App\Http\Controllers\Api;

use App\Actions\CreateVisualAutomation;
use App\Actions\DeleteVisualAutomation;
use App\Actions\UpdateVisualAutomation;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\UpdateVisualAutomationRequest;
use App\Http\Requests\StoreVisualAutomationRequest;
use App\Http\Resources\VisualAutomationResource;
use App\Models\VisualAutomation;
use App\Support\VisualAutomationReentry;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

#[Group('Visual automations', 'A visual automation is a workflow graph: 1 to 5 triggers, then actions, delays and yes or no conditions. The optional goals and exit conditions of the workflow end the run of a contact that meets one of them. The re-entry setting decides if a contact can enter it again. A new automation is a draft. A live automation cannot be changed. Pause it first with the status endpoint.', weight: 13)]
class VisualAutomationController extends Controller
{
    /**
     * List visual automations.
     *
     * Returns the visual automations of your client, newest first, with the
     * number of contacts that entered each one and the number of contacts in
     * it now.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'status' => ['sometimes', Rule::in([VisualAutomation::STATUS_DRAFT, VisualAutomation::STATUS_LIVE])],
            'per_page' => ['sometimes', 'integer', 'min:1'],
            'cursor' => ['sometimes', 'nullable', 'string'],
        ]);

        $automations = $this->query()
            ->when($request->filled('status'), fn (Builder $query) => $query->where('status', $request->input('status')))
            ->latest('id')
            ->cursorPaginate(max(1, min(100, (int) $request->input('per_page', 25))))
            ->withQueryString();

        return VisualAutomationResource::collection($automations);
    }

    /**
     * Get a visual automation.
     *
     * Returns one visual automation with its whole workflow graph.
     */
    public function show(int $visualAutomationId): JsonResponse
    {
        return VisualAutomationResource::make($this->query()->findOrFail($visualAutomationId))->response();
    }

    /**
     * Create a visual automation.
     *
     * Creates a draft with the same checks as the dashboard. A draft enrolls
     * no contact. Switch it on with the status endpoint.
     */
    public function store(StoreVisualAutomationRequest $request, CreateVisualAutomation $createVisualAutomation): JsonResponse
    {
        $data = $request->validated();

        $automation = $createVisualAutomation->handle(
            $request->user(),
            $this->definitionOf($data),
            isset($data['project_ids']) ? array_map('intval', $data['project_ids']) : null,
        );

        return VisualAutomationResource::make($this->query()->findOrFail($automation->id))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Update a visual automation.
     *
     * Changes the fields that you send. A sent `workflow` replaces the whole
     * stored workflow, with its `goals` and `exit_conditions`. A sent `reentry` of `never` clears `reentry_wait_days`. A live automation cannot be changed: the response is
     * 422. Pause it with the status endpoint first. Only `project_ids` can
     * change on a live automation.
     */
    public function update(UpdateVisualAutomationRequest $request, int $visualAutomationId, UpdateVisualAutomation $updateVisualAutomation): JsonResponse
    {
        $automation = VisualAutomation::query()->findOrFail($visualAutomationId);
        $data = $request->validated();
        $definition = $this->definitionOf($data);

        DB::transaction(function () use ($automation, $data, $definition, $updateVisualAutomation): void {
            if ($definition !== []) {
                $updateVisualAutomation->handle($automation, [
                    'name' => $automation->name,
                    'workflow' => $automation->workflow,
                    ...$definition,
                ]);
            }

            if (array_key_exists('project_ids', $data)) {
                $automation->syncProjects(array_map('intval', $data['project_ids']));
            }
        });

        return VisualAutomationResource::make($this->query()->findOrFail($automation->id))->response();
    }

    /**
     * Delete a visual automation.
     *
     * Deletes the automation. The contacts in it stop at their current step.
     * If another automation starts this automation, the response is 422.
     * Remove the start_automation step from that automation first.
     */
    public function destroy(int $visualAutomationId, DeleteVisualAutomation $deleteVisualAutomation): Response
    {
        $deleteVisualAutomation->handle(VisualAutomation::query()->findOrFail($visualAutomationId));

        return response()->noContent();
    }

    /**
     * The attributes to save from the validated data, without the projects.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function definitionOf(array $data): array
    {
        return [
            ...Arr::only($data, ['name', 'workflow']),
            ...VisualAutomationReentry::attributes($data),
        ];
    }

    /**
     * @return Builder<VisualAutomation>
     */
    private function query(): Builder
    {
        return VisualAutomation::query()->withEnrollmentCounts();
    }
}

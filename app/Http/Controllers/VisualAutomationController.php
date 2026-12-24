<?php

namespace App\Http\Controllers;

use App\Actions\DeleteVisualAutomation;
use App\Actions\UpdateVisualAutomation;
use App\Http\Controllers\Concerns\SyncsProjectAssignments;
use App\Http\Requests\StoreVisualAutomationRequest;
use App\Http\Resources\EmailIdentityResource;
use App\Http\Resources\TopicResource;
use App\Http\Resources\VisualAutomationEmailResource;
use App\Http\Resources\VisualAutomationResource;
use App\Models\ContactAttribute;
use App\Models\EmailIdentity;
use App\Models\MailList;
use App\Models\Project;
use App\Models\Segment;
use App\Models\Sequence;
use App\Models\Tag;
use App\Models\Topic;
use App\Models\VisualAutomation;
use App\Models\VisualAutomationContactStep;
use App\Services\VisualAutomationEmailStats;
use App\Support\LinkNameCatalog;
use App\Support\VisualAutomationReentry;
use App\Support\Webhooks\VisualAutomationWebhookSecret;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Inertia\Inertia;
use Inertia\Response;

class VisualAutomationController extends Controller
{
    use SyncsProjectAssignments;

    public function index(Request $request): Response
    {
        $automations = VisualAutomation::query()
            ->withEnrolledContactsCount()
            ->with('projects:projects.id')
            ->latest('id')
            ->get();

        return Inertia::render('visual-automations/Index', [
            'automations' => VisualAutomationResource::collection($automations)->resolve($request),
            'projects' => Project::query()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function create(Request $request): Response
    {
        $catalogs = $this->catalogOptions($request);

        return Inertia::render('visual-automations/Show', [
            'mode' => 'create',
            'automation' => null,
            ...$catalogs,
        ]);
    }

    public function store(StoreVisualAutomationRequest $request): RedirectResponse
    {
        $data = $request->validated();

        $automation = $request->user()->visualAutomations()->create([
            ...Arr::except($data, ['project_ids']),
            ...VisualAutomationReentry::attributes($data),
        ]);

        $this->syncProjectsWhenPresent($automation, $data);

        return to_route('visual-automations.show', $automation);
    }

    public function show(Request $request, $visualAutomationId, VisualAutomationEmailStats $emailStats): Response
    {
        $automation = VisualAutomation::query()
            ->withEnrolledContactsCount()
            ->findOrFail($visualAutomationId);

        $nodeStepCounts = VisualAutomationContactStep::query()
            ->whereHas('enrollment', fn ($q) => $q->where('visual_automation_id', $automation->id))
            ->whereIn('status', [
                VisualAutomationContactStep::STATUS_PENDING,
                VisualAutomationContactStep::STATUS_WAITING,
            ])
            ->selectRaw('node_id, count(*) as count')
            ->groupBy('node_id')
            ->pluck('count', 'node_id')
            ->all();

        $catalogs = $this->catalogOptions($request, $automation->id);

        return Inertia::render('visual-automations/Show', [
            'mode' => 'edit',
            'automation' => VisualAutomationResource::make($automation)->resolve($request),
            'nodeStepCounts' => $nodeStepCounts,
            'webhookSecret' => VisualAutomationWebhookSecret::for($automation->id),
            ...$this->emailProps($request, $automation, $emailStats),
            ...$catalogs,
        ]);
    }

    /**
     * The emails of the send_email nodes by node id, with their numbers, and
     * the senders that the email editor offers.
     *
     * @return array{emails: array<string, array<string, mixed>>, emailIdentities: array<int, array<string, mixed>>}
     */
    private function emailProps(Request $request, VisualAutomation $automation, VisualAutomationEmailStats $emailStats): array
    {
        $stats = $emailStats->forAutomation($automation);

        return [
            'emails' => $automation->emails()
                ->with(['message.emailIdentity', 'message.template'])
                ->orderBy('id')
                ->get()
                ->mapWithKeys(fn ($email): array => [$email->node_id => VisualAutomationEmailResource::make($email)->withStats($stats)->resolve($request)])
                ->all(),
            'emailIdentities' => EmailIdentityResource::collection(EmailIdentity::query()->orderBy('email')->get())->resolve($request),
        ];
    }

    public function update(StoreVisualAutomationRequest $request, $visualAutomationId, UpdateVisualAutomation $updateVisualAutomation): RedirectResponse
    {
        $automation = VisualAutomation::query()
            ->findOrFail($visualAutomationId);

        $data = $request->validated();

        $updateVisualAutomation->handle($automation, [
            ...Arr::only($data, ['name', 'workflow']),
            ...VisualAutomationReentry::attributes($data),
        ]);

        $this->syncProjectsWhenPresent($automation, $data);

        return back();
    }

    public function destroy(Request $request, $visualAutomationId, DeleteVisualAutomation $deleteVisualAutomation): RedirectResponse
    {
        $deleteVisualAutomation->handle(VisualAutomation::query()->findOrFail($visualAutomationId));

        return to_route('visual-automations.index');
    }

    /**
     * @return array{
     *     lists: array<int, array{id: int, name: string}>,
     *     tags: array<int, array{id: int, name: string}>,
     *     sequences: array<int, array{id: int, name: string, status: string}>,
     *     automations: array<int, array{id: int, name: string, status: string}>,
     *     segments: array<int, array{id: int, name: string, status: string}>,
     *     attributes: list<string>,
     *     linkNames: list<string>
     * }
     */
    private function catalogOptions(Request $request, ?int $exceptAutomationId = null): array
    {
        $lists = MailList::query()->orderBy('name')->get(['id', 'name']);
        $tags = Tag::query()->orderBy('name')->get(['id', 'name']);
        $topics = Topic::query()
            ->with(['list:id,name'])
            ->orderBy('name')
            ->get();
        $sequences = Sequence::query()->orderBy('name')->get(['id', 'name', 'status']);
        $automations = VisualAutomation::query()
            ->when($exceptAutomationId !== null, fn ($query) => $query->whereKeyNot($exceptAutomationId))
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name', 'status']);

        return [
            'lists' => $lists->map(fn ($list) => ['id' => $list->id, 'name' => $list->name])->all(),
            'tags' => $tags->map(fn ($tag) => ['id' => $tag->id, 'name' => $tag->name])->all(),
            'topics' => TopicResource::collection($topics)->resolve($request),
            'sequences' => $sequences->map(fn ($sequence) => [
                'id' => $sequence->id,
                'name' => $sequence->name,
                'status' => $sequence->status->value,
            ])->all(),
            'automations' => $automations->map(fn (VisualAutomation $automation) => [
                'id' => $automation->id,
                'name' => $automation->name,
                'status' => $automation->status,
            ])->all(),
            ...$this->conditionCatalogs(),
        ];
    }

    /**
     * The segments and the attribute names for the segment and attribute
     * conditions and the attribute trigger, and the link names for the link
     * trigger. An archived segment stays in the list, so a condition that
     * uses it still shows its name.
     *
     * @return array{
     *     segments: array<int, array{id: int, name: string, status: string}>,
     *     attributes: array<int, string>,
     *     linkNames: list<string>
     * }
     */
    private function conditionCatalogs(): array
    {
        return [
            'segments' => Segment::query()
                ->orderBy('name')
                ->get(['id', 'name', 'archived_at'])
                ->map(fn (Segment $segment): array => [
                    'id' => $segment->id,
                    'name' => $segment->name,
                    'status' => $segment->isArchived() ? 'archived' : 'active',
                ])
                ->all(),
            'attributes' => ContactAttribute::query()->orderBy('name')->pluck('name')->all(),
            'linkNames' => LinkNameCatalog::names(),
        ];
    }
}

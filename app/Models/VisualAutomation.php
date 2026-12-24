<?php

namespace App\Models;

use App\Models\Concerns\BelongsToClient;
use App\Models\Concerns\HasProjects;
use App\Support\VisualAutomationLinkTriggerRules;
use Database\Factories\VisualAutomationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class VisualAutomation extends Model
{
    /** @use HasFactory<VisualAutomationFactory> */
    use BelongsToClient, HasFactory, HasProjects;

    const STATUS_DRAFT = 'draft';

    const STATUS_LIVE = 'live';

    /**
     * The trigger types that start on each event of their type.
     */
    private const TRIGGERS_WITHOUT_VALUE = ['contact_subscribed', 'contact_resubscribed', 'api'];

    /**
     * @var list<string>
     */
    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'workflow' => 'array',
            'reentry_wait_days' => 'integer',
        ];
    }

    /**
     * @param  Builder<VisualAutomation>  $query
     */
    public function scopeLive(Builder $query): void
    {
        $query->where('status', self::STATUS_LIVE);
    }

    /**
     * Add `enrollments_count` (all contacts that entered the automation),
     * `active_enrollments_count` (the contacts in it now) and the project ids.
     * With re-entry, a contact can have many enrollments, so the first count
     * counts distinct contacts.
     *
     * @param  Builder<VisualAutomation>  $query
     */
    public function scopeWithEnrollmentCounts(Builder $query): void
    {
        $query->withEnrolledContactsCount()->withCount([
            'enrollments as active_enrollments_count' => fn (Builder $enrollments) => $enrollments->where('status', 'active'),
        ])->with('projects:projects.id');
    }

    /**
     * Add `enrollments_count`: the number of distinct contacts that entered
     * the automation. A contact that entered again counts one time. The
     * index on (visual_automation_id, contact_id) serves the subquery.
     *
     * @param  Builder<VisualAutomation>  $query
     */
    public function scopeWithEnrolledContactsCount(Builder $query): void
    {
        $query->withCount([
            'enrollments' => fn (Builder $enrollments) => $enrollments->select(DB::raw('count(distinct contact_id)')),
        ]);
    }

    /**
     * Whether a trigger has this type and matches one of the IDs. A trigger
     * without a value matches each ID.
     *
     * @param  array<int, int>  $ids
     */
    public function isTriggeredBy(string $triggerType, array $ids): bool
    {
        return $this->matchingTrigger($triggerType, $ids) !== null;
    }

    /**
     * The first trigger node, in the order of the workflow, that starts on
     * this event. A contact enters the workflow through this trigger.
     *
     * The values are the ids of the tags, lists or sequences of the event,
     * the keys of the changed attributes, or the name of the clicked link. A
     * trigger with no value or no attribute key matches each one. A link
     * trigger matches only its own link name. The subscribe, resubscribe and
     * API triggers have no value.
     *
     * @param  array<int, int|string>  $values
     * @return array<string, mixed>|null
     */
    public function matchingTrigger(string $triggerType, array $values = []): ?array
    {
        foreach ($this->triggerNodes() as $node) {
            if (self::triggerMatches((array) ($node['data'] ?? []), $triggerType, $values)) {
                return $node;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, int|string>  $values
     */
    private static function triggerMatches(array $data, string $triggerType, array $values): bool
    {
        if (($data['trigger_type'] ?? null) !== $triggerType) {
            return false;
        }

        if (in_array($triggerType, self::TRIGGERS_WITHOUT_VALUE, true)) {
            return true;
        }

        if ($triggerType === VisualAutomationLinkTriggerRules::KIND) {
            $name = VisualAutomationLinkTriggerRules::normalizedName(['data' => $data]);

            return $name !== null && in_array($name, $values, true);
        }

        if ($triggerType === 'attribute_changed') {
            $key = $data['attribute_key'] ?? null;

            return $key === null || $key === '' || in_array($key, $values, true);
        }

        $value = $data['value'] ?? null;

        return $value === null || in_array((int) $value, $values, true);
    }

    /**
     * @return BelongsTo<Client, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<VisualAutomationEnrollment, $this>
     */
    public function enrollments(): HasMany
    {
        return $this->hasMany(VisualAutomationEnrollment::class);
    }

    /**
     * The emails of the send_email nodes.
     *
     * @return HasMany<VisualAutomationEmail, $this>
     */
    public function emails(): HasMany
    {
        return $this->hasMany(VisualAutomationEmail::class);
    }

    /**
     * The first trigger node of the workflow graph.
     *
     * @return array<string, mixed>|null
     */
    public function triggerNode(): ?array
    {
        return $this->triggerNodes()[0] ?? null;
    }

    /**
     * The trigger nodes of the workflow graph. Each trigger is an entry point.
     *
     * @return list<array<string, mixed>>
     */
    public function triggerNodes(): array
    {
        $nodes = $this->workflow['nodes'] ?? [];

        return array_values(array_filter(
            is_array($nodes) ? $nodes : [],
            fn (mixed $node): bool => is_array($node) && ($node['type'] ?? '') === 'trigger',
        ));
    }

    /**
     * Get outgoing edges from a given node.
     *
     * @return array<int, array<string, mixed>>
     */
    public function outgoingEdges(string $nodeId, ?string $sourceHandle = null): array
    {
        $edges = $this->workflow['edges'] ?? [];

        return array_values(array_filter($edges, function (array $edge) use ($nodeId, $sourceHandle) {
            if ($edge['source'] !== $nodeId) {
                return false;
            }

            if ($sourceHandle !== null) {
                return ($edge['sourceHandle'] ?? null) === $sourceHandle;
            }

            return true;
        }));
    }

    /**
     * Find a node by its ID in the workflow.
     *
     * @return array<string, mixed>|null
     */
    public function findNode(string $nodeId): ?array
    {
        $nodes = $this->workflow['nodes'] ?? [];

        foreach ($nodes as $node) {
            if ($node['id'] === $nodeId) {
                return $node;
            }
        }

        return null;
    }
}

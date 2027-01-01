<?php

namespace App\Console\Commands;

use App\Enums\NewsletterStatus;
use App\Models\Newsletter;
use App\Models\Segment;
use App\Models\Sequence;
use App\Models\SequenceStep;
use App\Services\ContactFilterService;
use App\Support\Tenant;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class AudienceFiltersCheckCommand extends Command
{
    protected $signature = 'audience-filters:check';

    protected $description = 'List the stored audiences that reach no contact because a filter or a segment cannot be read (read-only)';

    private const MISSING_SEGMENT = 'the segment does not exist in this client, so the audience reaches no contact. Choose another segment.';

    private bool $found = false;

    public function __construct(private readonly ContactFilterService $contactFilters)
    {
        parent::__construct();
    }

    /**
     * Read each record as its own client. Only the root query removes the
     * client scope. The segment of a newsletter or a sequence loads inside
     * `Tenant::run()`. A sequence step has no client_id, so it takes the
     * client of its sequence from a join.
     */
    public function handle(): int
    {
        $this->check(Segment::withoutGlobalScopes(), fn (Segment $segment): ?string => $this->filterResult($segment->filters));

        $this->check(
            Sequence::withoutGlobalScopes(),
            fn (Sequence $sequence): ?string => $this->audienceResult($sequence),
        );

        $this->check(
            SequenceStep::query()
                ->join('sequences', 'sequences.id', '=', 'sequence_steps.sequence_id')
                ->select('sequence_steps.*', 'sequences.client_id as sequence_client_id'),
            fn (SequenceStep $step): ?string => $this->filterResult($step->filters),
            'sequence_client_id',
        );

        $this->check(
            Newsletter::withoutGlobalScopes()->whereIn('status', [NewsletterStatus::Draft, NewsletterStatus::Scheduled]),
            fn (Newsletter $newsletter): ?string => $this->audienceResult($newsletter),
        );

        if (! $this->found) {
            $this->line('Each stored audience filter can be read: no action.');
        }

        return self::SUCCESS;
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  callable(TModel): ?string  $result
     */
    private function check(Builder $query, callable $result, string $clientColumn = 'client_id'): void
    {
        $table = $query->getModel()->getTable();

        $query->lazyById(200, "{$table}.id", 'id')->each(function (Model $record) use ($result, $clientColumn): void {
            $clientId = (int) $record->getAttribute($clientColumn);
            $line = Tenant::run($clientId, fn (): ?string => $result($record));

            if ($line !== null) {
                $this->found = true;
                $this->line("Client {$clientId}, ".class_basename($record)." {$record->getKey()}: {$line}");
            }
        });
    }

    /**
     * A newsletter or a sequence with a segment uses the filters of the
     * segment, and the check of that segment reports them.
     */
    private function audienceResult(Newsletter|Sequence $record): ?string
    {
        if ($record->segmentIsMissing()) {
            return self::MISSING_SEGMENT;
        }

        return $record->segment_id === null ? $this->filterResult($record->filters) : null;
    }

    private function filterResult(mixed $filters): ?string
    {
        $filters = is_array($filters) ? array_values($filters) : [];
        $positions = $this->contactFilters->unreadableFilters($filters);

        if ($positions === []) {
            return null;
        }

        $names = array_map(function (int $position) use ($filters): string {
            $category = $filters[$position - 1]['category'] ?? null;

            return "filter {$position} (".(is_string($category) ? $category : 'unknown').')';
        }, $positions);

        $verb = count($positions) === 1 ? 'cannot be read and reaches' : 'cannot be read and reach';

        return implode(', ', $names)." {$verb} no contact. Open the record and fix the filter.";
    }
}

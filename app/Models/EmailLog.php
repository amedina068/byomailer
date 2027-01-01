<?php

namespace App\Models;

use App\Models\Concerns\BelongsToClient;
use Database\Factories\EmailLogFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

class EmailLog extends Model
{
    /** @use HasFactory<EmailLogFactory> */
    use BelongsToClient, HasFactory, MassPrunable;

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
            'request_payload' => 'array',
            'response_payload' => 'array',
            'sns_payload' => 'array',
            'logged_at' => 'datetime',
        ];
    }

    /**
     * The scheduled `model:prune` runs with no tenant and prunes every client.
     *
     * No index starts with `logged_at`, so a filter on the date alone reads the
     * full table. The rows are in the order of time. The id of the first row to
     * keep stops the read there.
     *
     * @return Builder<EmailLog>
     */
    public function prunable(): Builder
    {
        $days = (int) config('email-logs.retention_days');
        $query = static::withoutGlobalScopes();

        if ($days <= 0) {
            return $query->whereRaw('1 = 0');
        }

        $cutoff = now()->subDays($days);
        $firstIdToKeep = static::withoutGlobalScopes()->where('logged_at', '>=', $cutoff)->orderBy('id')->value('id');

        return $query
            ->where('logged_at', '<', $cutoff)
            ->when($firstIdToKeep !== null, fn (Builder $query): Builder => $query->where('id', '<', $firstIdToKeep));
    }
}

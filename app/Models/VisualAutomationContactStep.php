<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VisualAutomationContactStep extends Model
{
    const STATUS_PENDING = 'pending';

    const STATUS_WAITING = 'waiting';

    /**
     * A worker claimed the pending step and runs it now. A second worker
     * cannot claim it, so the step runs one time only.
     */
    const STATUS_PROCESSING = 'processing';

    const STATUS_COMPLETED = 'completed';

    const STATUS_SKIPPED = 'skipped';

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
            'wait_until' => 'datetime',
            'next_check_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<VisualAutomationEnrollment, $this>
     */
    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(VisualAutomationEnrollment::class, 'enrollment_id');
    }
}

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
     * The client of the automation of this step. A send_email step is the
     * mailable of its mail row, and the unsubscribe links check this client.
     * The links have no tenant, so the query reads all clients.
     */
    public function clientId(): ?int
    {
        $clientId = VisualAutomation::withoutGlobalScopes()
            ->whereKey(VisualAutomationEnrollment::query()->whereKey($this->enrollment_id)->select('visual_automation_id'))
            ->value('client_id');

        return $clientId === null ? null : (int) $clientId;
    }

    /**
     * @return BelongsTo<VisualAutomationEnrollment, $this>
     */
    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(VisualAutomationEnrollment::class, 'enrollment_id');
    }
}

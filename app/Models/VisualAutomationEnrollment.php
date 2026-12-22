<?php

namespace App\Models;

use App\Enums\EnrollmentExitReason;
use Database\Factories\VisualAutomationEnrollmentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VisualAutomationEnrollment extends Model
{
    /** @use HasFactory<VisualAutomationEnrollmentFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $guarded = [];

    /**
     * `active_contact_id` holds the contact id while the enrollment is active
     * and is NULL after it ends. A unique index on it allows one active
     * enrollment per contact and automation. Each save sets the column from
     * the status, so every path that ends an enrollment clears it.
     */
    protected static function booted(): void
    {
        static::saving(function (VisualAutomationEnrollment $enrollment): void {
            $enrollment->active_contact_id = $enrollment->status === 'active' ? $enrollment->contact_id : null;
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'enrolled_at' => 'datetime',
            'completed_at' => 'datetime',
            'exit_reason' => EnrollmentExitReason::class,
        ];
    }

    /**
     * @return BelongsTo<VisualAutomation, $this>
     */
    public function visualAutomation(): BelongsTo
    {
        return $this->belongsTo(VisualAutomation::class);
    }

    /**
     * @return BelongsTo<Contact, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /**
     * @return HasMany<VisualAutomationContactStep, $this>
     */
    public function steps(): HasMany
    {
        return $this->hasMany(VisualAutomationContactStep::class, 'enrollment_id');
    }
}

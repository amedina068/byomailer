<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\User;
use App\Models\VisualAutomation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The re-entry migration keeps each enrollment as history and marks the
 * active enrollments. Existing automations keep the one-entry rule.
 */
class VisualAutomationReentryMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_17_100000_add_reentry_to_visual_automations.php');
    }

    public function test_the_migration_keeps_existing_enrollments_and_marks_the_active_ones(): void
    {
        $user = User::factory()->create();
        $automation = VisualAutomation::factory()->for($user)->live()->create();
        $active = Contact::factory()->for($user)->create();
        $completed = Contact::factory()->for($user)->create();

        $migration = $this->migration();
        $migration->down();

        $this->assertFalse(Schema::hasColumn('visual_automation_enrollments', 'active_contact_id'));
        $this->assertFalse(Schema::hasColumn('visual_automations', 'reentry'));

        $activeId = $this->insertEnrollment($automation, $active, 'active');
        $completedId = $this->insertEnrollment($automation, $completed, 'completed');

        $migration->up();

        $rows = DB::table('visual_automation_enrollments')
            ->whereIn('id', [$activeId, $completedId])
            ->orderBy('id')
            ->get(['id', 'contact_id', 'status', 'active_contact_id']);

        $this->assertCount(2, $rows);
        $this->assertSame([$active->id, null], $rows->map(fn (object $row): ?int => $row->active_contact_id === null ? null : (int) $row->active_contact_id)->all());
        $this->assertSame(['active', 'completed'], $rows->pluck('status')->all());

        $automation->refresh();
        $this->assertSame('never', $automation->reentry);
        $this->assertNull($automation->reentry_wait_days);
    }

    public function test_the_rollback_keeps_the_newest_enrollment_of_each_contact(): void
    {
        $user = User::factory()->create();
        $automation = VisualAutomation::factory()->for($user)->create();
        $contact = Contact::factory()->for($user)->create();
        $older = $this->insertEnrollment($automation, $contact, 'completed');
        $newest = $this->insertEnrollment($automation, $contact, 'active', $contact->id);

        $migration = $this->migration();
        $migration->down();

        $this->assertSame([$newest], DB::table('visual_automation_enrollments')
            ->where('contact_id', $contact->id)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all());
        $this->assertNotSame($older, $newest);

        $migration->up();
    }

    private function insertEnrollment(VisualAutomation $automation, Contact $contact, string $status, ?int $activeContactId = null): int
    {
        $row = [
            'visual_automation_id' => $automation->id,
            'contact_id' => $contact->id,
            'status' => $status,
            'enrolled_at' => now(),
            'completed_at' => $status === 'completed' ? now() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        if ($activeContactId !== null) {
            $row['active_contact_id'] = $activeContactId;
        }

        return (int) DB::table('visual_automation_enrollments')->insertGetId($row);
    }
}

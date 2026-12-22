<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A contact can enter a visual automation again when the automation
     * allows it. The enrollments of a contact stay as history.
     *
     * The old unique index allowed one enrollment per contact for life. The
     * new rule is one ACTIVE enrollment per contact. `active_contact_id`
     * holds the contact id while the enrollment is active and is NULL after
     * it ends. A unique index treats NULL values as different on MySQL and
     * SQLite, so the index refuses only a second active enrollment.
     *
     * The new indexes start with `visual_automation_id`. MySQL needs such an
     * index for the foreign key before the old unique index can go.
     */
    public function up(): void
    {
        Schema::table('visual_automations', function (Blueprint $table): void {
            $table->string('reentry')->default('never')->after('workflow');
            $table->unsignedSmallInteger('reentry_wait_days')->nullable()->after('reentry');
        });

        Schema::table('visual_automation_enrollments', function (Blueprint $table): void {
            $table->unsignedBigInteger('active_contact_id')->nullable()->after('contact_id');
        });

        DB::table('visual_automation_enrollments')
            ->where('status', 'active')
            ->update(['active_contact_id' => DB::raw('contact_id')]);

        Schema::table('visual_automation_enrollments', function (Blueprint $table): void {
            $table->unique(['visual_automation_id', 'active_contact_id'], 'va_enrollments_automation_active_contact_unique');
            $table->index(['visual_automation_id', 'contact_id'], 'va_enrollments_automation_contact_index');
        });

        Schema::table('visual_automation_enrollments', function (Blueprint $table): void {
            $table->dropUnique('va_enrollments_automation_contact_unique');
        });
    }

    /**
     * The old unique index allows one enrollment per contact. The rollback
     * keeps the newest enrollment of each contact and deletes the older ones.
     */
    public function down(): void
    {
        $newest = DB::table('visual_automation_enrollments')
            ->selectRaw('max(id) as id')
            ->groupBy('visual_automation_id', 'contact_id');

        DB::table('visual_automation_enrollments')
            ->whereNotIn('id', DB::query()->fromSub($newest, 'newest')->select('id'))
            ->delete();

        Schema::table('visual_automation_enrollments', function (Blueprint $table): void {
            $table->unique(['visual_automation_id', 'contact_id'], 'va_enrollments_automation_contact_unique');
        });

        Schema::table('visual_automation_enrollments', function (Blueprint $table): void {
            $table->dropUnique('va_enrollments_automation_active_contact_unique');
            $table->dropIndex('va_enrollments_automation_contact_index');
        });

        Schema::table('visual_automation_enrollments', function (Blueprint $table): void {
            $table->dropColumn('active_contact_id');
        });

        Schema::table('visual_automations', function (Blueprint $table): void {
            $table->dropColumn(['reentry', 'reentry_wait_days']);
        });
    }
};

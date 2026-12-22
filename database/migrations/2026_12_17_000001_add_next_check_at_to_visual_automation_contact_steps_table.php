<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A step that waits for a sequence has no wait_until. The cron polls it
     * again only after next_check_at. The ContactSequenceFinished listener
     * advances the step at once, so the poll is only a safety net.
     *
     * The cron finds the due steps by status and time, so both time columns
     * get an index that starts with the status.
     */
    public function up(): void
    {
        Schema::table('visual_automation_contact_steps', function (Blueprint $table): void {
            $table->timestamp('next_check_at')->nullable()->after('wait_until');
            $table->index(['status', 'wait_until'], 'va_contact_steps_status_wait_until_index');
            $table->index(['status', 'next_check_at'], 'va_contact_steps_status_next_check_at_index');
        });
    }

    public function down(): void
    {
        Schema::table('visual_automation_contact_steps', function (Blueprint $table): void {
            $table->dropIndex('va_contact_steps_status_wait_until_index');
            $table->dropIndex('va_contact_steps_status_next_check_at_index');
        });

        Schema::table('visual_automation_contact_steps', function (Blueprint $table): void {
            $table->dropColumn('next_check_at');
        });
    }
};

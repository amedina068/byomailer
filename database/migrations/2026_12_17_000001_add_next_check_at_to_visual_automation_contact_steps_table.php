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
     */
    public function up(): void
    {
        Schema::table('visual_automation_contact_steps', function (Blueprint $table): void {
            $table->timestamp('next_check_at')->nullable()->after('wait_until');
        });
    }

    public function down(): void
    {
        Schema::table('visual_automation_contact_steps', function (Blueprint $table): void {
            $table->dropColumn('next_check_at');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `start_depth` counts the start_automation steps in a chain. An
     * enrollment from a trigger has depth 0. An enrollment from a
     * start_automation step has the depth of the source enrollment plus 1.
     * The engine refuses a start above VisualAutomationEngine::MAX_START_DEPTH.
     */
    public function up(): void
    {
        Schema::table('visual_automation_enrollments', function (Blueprint $table): void {
            $table->unsignedTinyInteger('start_depth')->default(0)->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('visual_automation_enrollments', function (Blueprint $table): void {
            $table->dropColumn('start_depth');
        });
    }
};

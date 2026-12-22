<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Why a contact left a visual automation: `goal` or `exit_condition`.
     * NULL means that the enrollment is active or ended in another way. The
     * nullable column goes at the end of the table, so MySQL 8 adds it with
     * no copy of the table.
     */
    public function up(): void
    {
        Schema::table('visual_automation_enrollments', function (Blueprint $table): void {
            $table->string('exit_reason', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('visual_automation_enrollments', function (Blueprint $table): void {
            $table->dropColumn('exit_reason');
        });
    }
};

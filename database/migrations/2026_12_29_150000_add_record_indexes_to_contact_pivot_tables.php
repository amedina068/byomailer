<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const RECORD_KEYS = [
        'contact_tag' => 'tag_id',
        'contact_list' => 'list_id',
        'contact_sequence' => 'sequence_id',
    ];

    /**
     * MySQL makes an index for each foreign key, so this migration changes
     * nothing there. SQLite makes no such index.
     */
    public function up(): void
    {
        foreach (self::RECORD_KEYS as $table => $column) {
            if (! Schema::hasIndex($table, [$column])) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($column));
            }
        }
    }

    public function down(): void
    {
        foreach (self::RECORD_KEYS as $table => $column) {
            if (Schema::hasIndex($table, "{$table}_{$column}_index")) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex([$column]));
            }
        }
    }
};

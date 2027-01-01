<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEX = 'contacts_client_email_key_index';

    /**
     * `email_key` is the email in lowercase. It is a virtual generated column,
     * so the database computes it and the migration writes no contact row. The
     * index makes the lookup of an email fast on a table with many contacts.
     *
     * The column and the index are two statements. MySQL cannot build them
     * without a table copy in one statement. Each statement has its own check,
     * so the migration can run again after it stops between them.
     *
     * The index is not unique: an old SQLite database can have two contacts
     * for one email, and this migration does not join or delete them.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('contacts', 'email_key')) {
            Schema::table('contacts', fn (Blueprint $table) => $table->string('email_key')->nullable()->virtualAs('LOWER(email)'));
        }

        if (! Schema::hasIndex('contacts', self::INDEX)) {
            Schema::table('contacts', fn (Blueprint $table) => $table->index(['client_id', 'email_key', 'unsubscribed_at'], self::INDEX));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('contacts', self::INDEX)) {
            Schema::table('contacts', fn (Blueprint $table) => $table->dropIndex(self::INDEX));
        }

        if (Schema::hasColumn('contacts', 'email_key')) {
            Schema::table('contacts', fn (Blueprint $table) => $table->dropColumn('email_key'));
        }
    }
};

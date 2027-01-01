<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The email of a send_email node of a visual automation. The subject, the
     * sender and the body are in a Message (the polymorphic `messageable`),
     * not in the workflow JSON. `node_id` is the id of the node in the
     * workflow. Each node has at most one email.
     */
    public function up(): void
    {
        Schema::create('visual_automation_emails', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->foreignId('visual_automation_id')->constrained()->cascadeOnDelete();
            $table->string('node_id');
            $table->timestamps();

            $table->unique(['visual_automation_id', 'node_id'], 'va_emails_automation_node_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('visual_automation_emails');
    }
};

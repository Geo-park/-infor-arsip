<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('actor_type', 50); // 'admin', 'application', 'system'
            $table->string('actor_id', 100)->nullable();
            $table->foreignUuid('document_id')->nullable()->constrained('documents')->onDelete('set null');
            $table->foreignUuid('issuance_attempt_id')->nullable()->constrained('issuance_attempts')->onDelete('set null');
            $table->string('event_type', 100);
            $table->json('context_sanitized');
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['event_type', 'created_at'], 'idx_audit_event_created');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};

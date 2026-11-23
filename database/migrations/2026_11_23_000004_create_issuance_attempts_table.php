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
        Schema::create('issuance_attempts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('application_id')->constrained('integrated_applications')->onDelete('restrict');
            $table->string('source_document_id', 100);
            $table->string('approval_ref', 100);
            $table->uuid('idempotency_key');
            $table->char('request_fingerprint', 64);
            $table->foreignUuid('document_id')->nullable()->constrained('documents')->onDelete('restrict');
            $table->string('state', 30)->default('received'); // 'received', 'processing', 'issued', 'failed', 'unknown'
            $table->string('failure_code', 100)->nullable();
            $table->text('failure_reason')->nullable();
            $table->timestampTz('failed_at')->nullable();
            $table->timestampsTz();

            $table->unique(['application_id', 'idempotency_key'], 'uq_issuance_app_idempotency');
            $table->index('state', 'idx_issuance_state');
            $table->index('approval_ref', 'idx_issuance_approval');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('issuance_attempts');
    }
};

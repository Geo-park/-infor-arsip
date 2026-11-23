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
        Schema::create('documents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('application_id')->constrained('integrated_applications')->onDelete('restrict');
            $table->string('source_document_id', 100);
            $table->string('approval_ref', 100);
            $table->uuid('idempotency_key');
            $table->string('document_number', 100);
            $table->string('document_type', 50)->default('surat_magang');
            $table->string('applicant_name', 255);
            $table->string('applicant_reference', 100)->nullable();
            $table->char('verification_token_hash', 64)->unique();
            $table->string('final_pdf_path', 500);
            $table->char('final_pdf_sha256', 64);
            $table->string('status', 20)->default('issued'); // 'issued', 'revoked'
            $table->timestampTz('issued_at');
            $table->timestampTz('revoked_at')->nullable();
            $table->foreignUuid('revoked_by_user_id')->nullable()->constrained('users')->onDelete('set null');
            $table->text('revocation_reason')->nullable();
            $table->timestampsTz();

            $table->unique(['application_id', 'source_document_id'], 'uq_documents_app_source');
            $table->unique(['application_id', 'approval_ref'], 'uq_documents_app_approval');
            $table->index('idempotency_key', 'idx_documents_idempotency');
            $table->index('status', 'idx_documents_status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('documents');
    }
};

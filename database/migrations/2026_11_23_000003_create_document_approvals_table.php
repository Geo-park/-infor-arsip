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
        Schema::create('document_approvals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('document_id')->unique()->constrained('documents')->onDelete('restrict');
            $table->string('source_approval_id', 100);
            $table->string('approver_name', 255);
            $table->string('approver_title', 100);
            $table->string('organization', 255);
            $table->string('department', 255);
            $table->timestampTz('approved_at');
            $table->char('preliminary_pdf_sha256', 64);
            $table->timestampsTz();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('document_approvals');
    }
};

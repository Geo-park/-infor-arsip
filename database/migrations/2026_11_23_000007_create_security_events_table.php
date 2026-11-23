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
        Schema::create('security_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('application_id')->nullable()->constrained('integrated_applications')->onDelete('set null');
            $table->string('category', 50); // 'unauthorized', 'tampering', 'brute_force', 'ssrf_attempt', 'replay'
            $table->string('severity', 20); // 'low', 'medium', 'high', 'critical'
            $table->string('source_fingerprint', 255);
            $table->string('action_taken', 100);
            $table->timestampTz('resolved_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['category', 'severity'], 'idx_security_cat_sev');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('security_events');
    }
};

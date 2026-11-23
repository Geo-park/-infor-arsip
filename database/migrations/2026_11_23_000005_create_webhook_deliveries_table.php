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
        Schema::create('webhook_deliveries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('issuance_attempt_id')->constrained('issuance_attempts')->onDelete('cascade');
            $table->uuid('event_id');
            $table->string('event_type', 50); // 'document.published', 'document.failed'
            $table->string('state', 20)->default('pending'); // 'pending', 'delivered', 'retrying', 'failed'
            $table->unsignedInteger('attempt_count')->default(0);
            $table->string('last_error_code', 50)->nullable();
            $table->text('last_error_message')->nullable();
            $table->timestampTz('next_attempt_at')->nullable();
            $table->timestampsTz();

            $table->index(['state', 'next_attempt_at'], 'idx_webhook_state_next');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('webhook_deliveries');
    }
};

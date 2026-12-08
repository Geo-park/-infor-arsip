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
        Schema::table('issuance_attempts', function (Blueprint $table) {
            $table->jsonb('payload')->nullable()->after('request_fingerprint');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('issuance_attempts', function (Blueprint $table) {
            $table->dropColumn('payload');
        });
    }
};

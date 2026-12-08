<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rental_applications', function (Blueprint $table): void {
            $table->dateTime('commission_paused_at')->nullable();
            $table->json('skipped_payout_days')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('rental_applications', function (Blueprint $table): void {
            $table->dropColumn(['commission_paused_at', 'skipped_payout_days']);
        });
    }
};

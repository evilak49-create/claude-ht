<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('sweep_batches', function (Blueprint $table): void {
            $table->foreignId('fee_account_id')->nullable()->constrained('payout_accounts');
            $table->string('fee_address', 64)->nullable();
            $table->timestamp('fee_authorized_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sweep_batches', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('fee_account_id');
            $table->dropColumn(['fee_address', 'fee_authorized_at']);
        });
    }
};

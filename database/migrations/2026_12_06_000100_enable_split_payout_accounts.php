<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payout_accounts', function (Blueprint $table): void {
            $table->boolean('uses_split_key')->default(false);
        });

        DB::table('withdrawal_settings')->insertOrIgnore([
            'token' => 'USDT', 'network' => 'TRC20', 'enabled' => true, 'minimum_cents' => 1000, 'fee_cents' => 0,
        ]);
    }

    public function down(): void
    {
        Schema::table('payout_accounts', function (Blueprint $table): void {
            $table->dropColumn('uses_split_key');
        });
    }
};

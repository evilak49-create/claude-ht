<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('withdrawal_settings', function (Blueprint $table): void {
            $table->boolean('enabled')->default(true)->change();
            $table->unsignedBigInteger('fee_cents')->default(0)->change();
        });

        DB::table('withdrawal_settings')->where([
            'id' => 1,
            'token' => 'USDT',
            'network' => 'BEP20',
            'enabled' => false,
            'minimum_cents' => 1000,
            'fee_type' => 'fixed',
            'fee_bps' => 0,
            'fee_cents' => 200,
        ])->update(['enabled' => true, 'fee_cents' => 0]);
    }

    public function down(): void
    {
        Schema::table('withdrawal_settings', function (Blueprint $table): void {
            $table->boolean('enabled')->default(false)->change();
            $table->unsignedBigInteger('fee_cents')->change();
        });
    }
};

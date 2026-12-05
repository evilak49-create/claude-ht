<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deposit_addresses', function (Blueprint $table): void {
            $table->string('custody_key_reference', 84)->nullable();
            $table->unique(['network', 'custody_key_reference'], 'deposit_addresses_custody_key_unique');
        });

        Schema::table('deposits', function (Blueprint $table): void {
            $table->string('sweep_signer', 12)->nullable();
        });

        DB::table('deposits')->whereIn('sweep_status', ['sending', 'completed', 'failed'])
            ->update(['sweep_signer' => 'gateway']);
    }

    public function down(): void
    {
        Schema::table('deposits', fn (Blueprint $table) => $table->dropColumn('sweep_signer'));
        Schema::table('deposit_addresses', function (Blueprint $table): void {
            $table->dropUnique('deposit_addresses_custody_key_unique');
            $table->dropColumn('custody_key_reference');
        });
    }
};

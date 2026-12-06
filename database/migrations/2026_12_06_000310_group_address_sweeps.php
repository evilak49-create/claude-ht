<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('deposits', function (Blueprint $table): void {
            $table->unsignedBigInteger('sweep_leader_id')->nullable()->index();
        });
        DB::table('deposits')->where('status', 'below_precision')->whereNotNull('deposit_address_id')
            ->whereNull('sweep_status')->update(['sweep_status' => 'queued']);
    }

    public function down(): void
    {
        Schema::table('deposits', function (Blueprint $table): void {
            $table->dropIndex(['sweep_leader_id']);
            $table->dropColumn('sweep_leader_id');
        });
    }
};

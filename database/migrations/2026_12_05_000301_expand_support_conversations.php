<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_conversations', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable()->change();
            $table->uuid('guest_id')->nullable()->unique();
        });
        Schema::table('support_exchanges', function (Blueprint $table) {
            $table->string('handoff_reason', 30)->nullable();
            $table->string('handoff_url', 2048)->nullable();
            $table->string('handoff_label', 255)->nullable();
            $table->timestamp('handoff_clicked_at')->nullable();
        });
    }

    public function down(): void
    {
        \Illuminate\Support\Facades\DB::table('support_conversations')->whereNull('user_id')->delete();
        Schema::table('support_exchanges', fn (Blueprint $table) => $table->dropColumn([
            'handoff_reason', 'handoff_url', 'handoff_label', 'handoff_clicked_at',
        ]));
        Schema::table('support_conversations', function (Blueprint $table) {
            $table->dropUnique(['guest_id']);
            $table->dropColumn('guest_id');
            $table->unsignedBigInteger('user_id')->nullable(false)->change();
        });
    }
};

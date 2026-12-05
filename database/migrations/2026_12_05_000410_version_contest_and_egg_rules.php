<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_contests', function (Blueprint $table): void {
            $table->unsignedInteger('sequence')->nullable()->unique();
            $table->dateTime('next_starts_at')->nullable()->change();
            $table->unsignedSmallInteger('first_prize_bps')->default(5000);
            $table->unsignedSmallInteger('second_prize_bps')->default(3000);
            $table->unsignedSmallInteger('third_prize_bps')->default(2000);
            $table->string('first_filler_phone', 40)->nullable()->change();
            $table->string('second_filler_phone', 40)->nullable()->change();
            $table->string('third_filler_phone', 40)->nullable()->change();
        });
        Schema::create('agent_contest_virtual_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('contest_id')->constrained('agent_contests')->cascadeOnDelete();
            $table->string('phone', 40);
            $table->unsignedInteger('initial_count')->default(0);
            $table->unsignedBigInteger('current_count')->default(0);
            $table->unsignedInteger('increment_base');
            $table->dateTime('last_updated_at')->nullable();
            $table->dateTime('reached_at')->nullable();
            $table->dateTime('next_update_at')->nullable();
            $table->boolean('enabled')->default(true);
            $table->timestamps();
            $table->unique(['contest_id', 'phone']);
        });

        foreach (['promotion_settings' => 'egg_first_bps', 'golden_egg_rounds' => 'first_bps'] as $table => $original) {
            $prefix = $table === 'promotion_settings' ? 'egg_' : '';
            Schema::table($table, function (Blueprint $blueprint) use ($prefix): void {
                $blueprint->unsignedSmallInteger($prefix.'first_max_bps')->default(9500);
                $blueprint->unsignedSmallInteger($prefix.'later_min_bps')->default(3000);
                $blueprint->unsignedSmallInteger($prefix.'later_max_bps')->default(3000);
            });
            DB::table($table)->update([$prefix.'first_max_bps' => DB::raw($original)]);
        }
    }

    public function down(): void
    {
        foreach (['promotion_settings' => 'egg_', 'golden_egg_rounds' => ''] as $table => $prefix) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn([
                $prefix.'first_max_bps', $prefix.'later_min_bps', $prefix.'later_max_bps',
            ]));
        }
        Schema::dropIfExists('agent_contest_virtual_entries');
        Schema::table('agent_contests', function (Blueprint $table): void {
            $table->dropUnique(['sequence']);
            $table->dropColumn(['sequence', 'first_prize_bps', 'second_prize_bps', 'third_prize_bps']);
        });
    }
};

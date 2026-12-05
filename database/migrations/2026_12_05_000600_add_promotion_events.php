<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('promotion_channels', function (Blueprint $table): void {
            $table->text('tracking_token')->nullable();
            $table->string('tracking_test_code', 80)->nullable();
        });
        Schema::table('promotion_visits', fn (Blueprint $table) => $table->text('tracking_context')->nullable());
        Schema::table('users', fn (Blueprint $table) => $table->text('promotion_tracking_context')->nullable());
        Schema::create('promotion_events', function (Blueprint $table): void {
            $table->id();
            $table->string('event_id', 64)->unique();
            $table->foreignId('promotion_channel_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('event', 32);
            $table->string('provider', 16);
            $table->string('destination', 80);
            $table->text('payload')->nullable();
            $table->string('state', 16);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('occurred_at');
            $table->timestamp('available_at');
            $table->timestamp('delivered_at')->nullable();
            $table->string('last_error', 100)->nullable();
            $table->index(['provider', 'state', 'available_at']);
            $table->index(['user_id', 'state', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('promotion_events');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('promotion_tracking_context'));
        Schema::table('promotion_visits', fn (Blueprint $table) => $table->dropColumn('tracking_context'));
        Schema::table('promotion_channels', fn (Blueprint $table) => $table->dropColumn(['tracking_token', 'tracking_test_code']));
    }
};

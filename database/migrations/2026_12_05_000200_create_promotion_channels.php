<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promotion_domains', function (Blueprint $table): void {
            $table->id();
            $table->string('host', 253)->unique();
            $table->boolean('enabled')->default(true);
            $table->string('note', 255)->nullable();
            $table->timestamps();
        });
        Schema::create('promotion_channels', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('promotion_domain_id')->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->string('tracking_type', 16)->default('none');
            $table->string('tracking_id', 80)->nullable();
            $table->string('note', 255)->nullable();
            $table->timestamps();
        });
        Schema::create('promotion_visits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('promotion_channel_id')->constrained()->cascadeOnDelete();
            $table->string('visitor', 64);
            $table->date('day');
            $table->timestamp('visited_at');
            $table->unique(['promotion_channel_id', 'visitor', 'day'], 'promotion_unique_daily_visitor');
            $table->index(['visitor', 'visited_at']);
        });
        Schema::create('promotion_costs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('promotion_channel_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->unsignedBigInteger('amount_cents');
            $table->timestamps();
            $table->unique(['promotion_channel_id', 'day']);
        });
        Schema::table('users', fn (Blueprint $table) => $table->foreignId('promotion_channel_id')->nullable()->constrained()->nullOnDelete());
    }
    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropConstrainedForeignId('promotion_channel_id'));
        foreach (['promotion_costs', 'promotion_visits', 'promotion_channels', 'promotion_domains'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

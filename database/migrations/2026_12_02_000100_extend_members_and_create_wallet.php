<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('email')->nullable()->change();
            $table->string('phone', 20)->nullable()->unique();
            $table->string('invite_code', 24)->nullable()->unique();
            $table->foreignId('inviter_id')->nullable()->constrained('users')->nullOnDelete();
            $table->bigInteger('balance_cents')->default(0);
            $table->string('payout_address', 42)->nullable();
            $table->dateTime('first_rental_at')->nullable();
            $table->dateTime('first_investment_at')->nullable();
            $table->index(['inviter_id', 'created_at']);
        });

        Schema::create('member_api_tokens', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('digest', 64)->unique();
            $table->dateTime('expires_at')->index();
        });

        Schema::create('wallet_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('type', 40);
            $table->string('reference', 120);
            $table->bigInteger('amount_cents');
            $table->bigInteger('balance_after_cents');
            $table->json('metadata')->nullable();
            $table->dateTime('created_at');
            $table->unique(['user_id', 'type', 'reference'], 'wallet_entry_reference_unique');
            $table->index(['user_id', 'created_at', 'id']);
        });

        Schema::create('member_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('operation', 120);
            $table->string('request_key', 100);
            $table->char('fingerprint', 64);
            $table->unsignedSmallInteger('status');
            $table->json('response');
            $table->dateTime('created_at')->index();
            $table->unique(['user_id', 'operation', 'request_key'], 'member_request_key_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('member_requests');
        Schema::dropIfExists('wallet_entries');
        Schema::dropIfExists('member_api_tokens');

        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex(['inviter_id', 'created_at']);
            $table->dropConstrainedForeignId('inviter_id');
            $table->dropUnique(['phone']);
            $table->dropUnique(['invite_code']);
            $table->dropColumn(['phone', 'invite_code', 'balance_cents', 'payout_address', 'first_rental_at', 'first_investment_at']);
        });
    }
};

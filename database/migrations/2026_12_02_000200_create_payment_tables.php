<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_networks', function (Blueprint $table): void {
            $table->string('code', 8)->primary();
            $table->boolean('enabled')->default(false);
            $table->string('sweep_address', 64)->nullable();
            $table->timestamps();
        });
        DB::table('payment_networks')->insert([['code' => 'TRC20'], ['code' => 'BEP20']]);

        Schema::create('deposit_methods', function (Blueprint $table): void {
            $table->id();
            $table->string('token', 8);
            $table->string('network', 8)->references('code')->on('payment_networks');
            $table->string('contract', 64);
            $table->unsignedSmallInteger('confirmations');
            $table->boolean('enabled')->default(false);
            $table->timestamps();
            $table->unique(['token', 'network']);
            $table->unique(['network', 'contract']);
        });

        Schema::create('deposit_addresses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->string('network', 8)->references('code')->on('payment_networks');
            $table->string('address', 64);
            $table->timestamps();
            $table->unique(['user_id', 'network']);
            $table->unique(['network', 'address']);
        });

        Schema::create('deposits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('deposit_method_id')->constrained();
            $table->foreignId('deposit_address_id')->constrained();
            $table->string('network', 8);
            $table->string('transaction_hash', 64);
            $table->unsignedInteger('transfer_index');
            $table->string('amount', 48);
            $table->unsignedBigInteger('amount_cents');
            $table->unsignedInteger('confirmations');
            $table->unsignedInteger('required_confirmations');
            $table->string('status', 20);
            $table->foreignId('wallet_entry_id')->nullable()->unique()->constrained();
            $table->timestamp('credited_at')->nullable();
            $table->string('sweep_status', 20)->nullable();
            $table->unsignedInteger('sweep_attempt')->default(1);
            $table->string('sweep_destination', 64)->nullable();
            $table->string('sweep_transaction_hash', 64)->nullable();
            $table->timestamp('sweep_next_attempt_at')->nullable();
            $table->timestamps();
            $table->unique(['network', 'transaction_hash', 'transfer_index'], 'deposits_chain_transfer_unique');
            $table->index(['user_id', 'wallet_entry_id']);
            $table->index(['sweep_status', 'sweep_next_attempt_at']);
        });

        Schema::create('withdrawal_settings', function (Blueprint $table): void {
            $table->id();
            $table->boolean('enabled')->default(false);
            $table->unsignedBigInteger('minimum_cents');
            $table->unsignedBigInteger('fee_cents');
            $table->timestamps();
        });
        DB::table('withdrawal_settings')->insert(['id' => 1, 'minimum_cents' => 1000, 'fee_cents' => 200]);

        Schema::create('withdrawals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->string('idempotency_key', 64);
            $table->string('address', 42);
            $table->unsignedBigInteger('amount_cents');
            $table->unsignedBigInteger('fee_cents');
            $table->unsignedBigInteger('total_debit_cents');
            $table->string('status', 20);
            $table->foreignId('wallet_entry_id')->nullable()->unique()->constrained();
            $table->foreignId('refund_wallet_entry_id')->nullable()->unique()->constrained('wallet_entries');
            $table->foreignId('reviewed_by')->nullable()->constrained('administrators')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('transaction_hash', 64)->nullable();
            $table->string('failure_reason')->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'idempotency_key']);
            $table->index(['status', 'next_attempt_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('withdrawals');
        Schema::dropIfExists('withdrawal_settings');
        Schema::dropIfExists('deposits');
        Schema::dropIfExists('deposit_addresses');
        Schema::dropIfExists('deposit_methods');
        Schema::dropIfExists('payment_networks');
    }
};

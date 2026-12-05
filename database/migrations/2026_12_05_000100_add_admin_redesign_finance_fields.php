<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('disabled_at')->nullable();
            $table->timestamp('temporary_password_expires_at')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->string('registration_ip', 45)->nullable();
            $table->string('registration_country', 2)->nullable();
            $table->string('payment_password')->nullable();
            $table->string('payout_network', 8)->default('BEP20');
            $table->string('payout_token', 8)->default('USDT');
        });

        Schema::create('member_admin_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('administrator_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 32);
            $table->text('reason')->nullable();
            $table->timestamp('created_at');
        });

        Schema::table('withdrawal_settings', function (Blueprint $table): void {
            $table->string('token', 8)->default('USDT');
            $table->string('network', 8)->default('BEP20');
            $table->string('fee_type', 12)->default('fixed');
            $table->unsignedSmallInteger('fee_bps')->default(0);
            $table->unique(['token', 'network']);
        });

        Schema::table('withdrawals', function (Blueprint $table): void {
            $table->string('token', 8)->default('USDT');
            $table->string('network', 8)->default('BEP20');
            $table->timestamp('completed_at')->nullable();
        });
        DB::table('withdrawals')->where('status', 'completed')->update(['completed_at' => DB::raw('updated_at')]);

        Schema::create('sweep_batches', function (Blueprint $table): void {
            $table->id();
            $table->string('token', 8);
            $table->string('network', 8);
            $table->string('destination', 64);
            $table->foreignId('administrator_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->timestamps();
        });
        Schema::table('deposits', function (Blueprint $table): void {
            $table->foreignId('sweep_batch_id')->nullable()->constrained()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('deposits', fn (Blueprint $table) => $table->dropConstrainedForeignId('sweep_batch_id'));
        Schema::dropIfExists('sweep_batches');
        Schema::table('withdrawals', fn (Blueprint $table) => $table->dropColumn(['token', 'network', 'completed_at']));
        Schema::table('withdrawal_settings', function (Blueprint $table): void {
            $table->dropUnique(['token', 'network']);
            $table->dropColumn(['token', 'network', 'fee_type', 'fee_bps']);
        });
        Schema::dropIfExists('member_admin_events');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn([
            'disabled_at', 'temporary_password_expires_at', 'last_login_at', 'registration_ip', 'registration_country',
            'payment_password', 'payout_network', 'payout_token',
        ]));
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payout_accounts', function (Blueprint $table): void {
            $table->id();
            $table->string('token', 8);
            $table->string('network', 8);
            $table->string('address', 64);
            $table->text('signing_account');
            $table->boolean('enabled')->default(false);
            $table->boolean('is_default')->default(false);
            $table->unsignedBigInteger('available_cents')->nullable();
            $table->timestamps();
            $table->unique(['token', 'network', 'address']);
        });
        Schema::table('withdrawals', fn (Blueprint $table) => $table->foreignId('payout_account_id')->nullable()->constrained()->restrictOnDelete());
    }

    public function down(): void
    {
        Schema::table('withdrawals', fn (Blueprint $table) => $table->dropConstrainedForeignId('payout_account_id'));
        Schema::dropIfExists('payout_accounts');
    }
};

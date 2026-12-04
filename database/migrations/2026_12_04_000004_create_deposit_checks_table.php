<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deposit_checks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('deposit_address_id')->constrained()->cascadeOnDelete();
            $table->foreignId('deposit_method_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('credit_cursor');
            $table->timestamp('created_at');
            $table->timestamp('expires_at');
            $table->index(['deposit_address_id', 'deposit_method_id', 'id'], 'deposit_checks_scope');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deposit_checks');
    }
};

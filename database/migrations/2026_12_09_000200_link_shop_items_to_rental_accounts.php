<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_items', function (Blueprint $table): void {
            $table->foreignId('rental_account_id')->nullable()->unique()->constrained();
        });
    }

    public function down(): void
    {
        Schema::table('shop_items', function (Blueprint $table): void {
            $table->dropUnique(['rental_account_id']);
            $table->dropForeign(['rental_account_id']);
            $table->dropColumn('rental_account_id');
        });
    }
};

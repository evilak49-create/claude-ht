<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_numbers', fn (Blueprint $table) => $table->string('number', 16)->change());

        foreach (['shop_orders', 'shop_items', 'rental_applications', 'deposits', 'withdrawals', 'investment_orders'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->string('order_no', 16)->nullable()->change());
        }
    }

    public function down(): void
    {
        // Keep the expanded columns so a rollback preserves already-issued order numbers.
    }
};

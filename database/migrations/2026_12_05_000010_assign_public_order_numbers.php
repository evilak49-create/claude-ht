<?php

use App\Services\OrderNumber;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const ORDERS = ['shop_orders', 'shop_items', 'rental_applications', 'deposits', 'withdrawals', 'investment_orders'];

    public function up(): void
    {
        Schema::create('order_numbers', fn (Blueprint $table) => $table->char('number', 14)->primary());
        $connection = DB::connection();
        foreach (self::ORDERS as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->char('order_no', 14)->nullable()->unique());
            $connection->table($name)->whereNull('order_no')->select('id')->chunkById(200, function ($rows) use ($connection, $name): void {
                $connection->transaction(function () use ($connection, $name, $rows): void {
                    foreach ($rows as $row) {
                        $connection->table($name)->where('id', $row->id)->update(['order_no' => OrderNumber::reserve($connection)]);
                    }
                });
            });
        }
    }

    public function down(): void
    {
        foreach (self::ORDERS as $name) {
            Schema::table($name, function (Blueprint $table) use ($name): void {
                $table->dropUnique($name.'_order_no_unique');
                $table->dropColumn('order_no');
            });
        }
        Schema::dropIfExists('order_numbers');
    }
};

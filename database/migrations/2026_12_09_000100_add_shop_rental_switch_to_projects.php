<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rental_projects', function (Blueprint $table): void {
            $table->boolean('shop_rental_enabled')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('rental_projects', function (Blueprint $table): void {
            $table->dropColumn('shop_rental_enabled');
        });
    }
};

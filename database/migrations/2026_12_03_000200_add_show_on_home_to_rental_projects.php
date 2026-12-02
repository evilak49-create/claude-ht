<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rental_projects', function (Blueprint $table): void {
            $table->boolean('show_on_home')->default(false);
        });

        DB::table('rental_projects')
            ->where('is_open', false)
            ->where('name', 'like', '【演示】账号出租 · %')
            ->update(['show_on_home' => true]);
    }

    public function down(): void
    {
        Schema::table('rental_projects', function (Blueprint $table): void {
            $table->dropColumn('show_on_home');
        });
    }
};

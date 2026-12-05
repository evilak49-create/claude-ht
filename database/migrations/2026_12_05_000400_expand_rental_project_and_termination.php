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
            $table->text('description')->nullable();
            $table->unsignedBigInteger('pickup_fee_cents')->nullable()->default(null)->change();
            $table->boolean('show_on_home')->default(true)->change();
            $table->unsignedSmallInteger('days')->default(30)->change();
        });
        DB::table('rental_projects')->where('is_open', true)->update(['show_on_home' => true]);

        Schema::table('rental_applications', function (Blueprint $table): void {
            $table->dateTime('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('administrators')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('rental_applications', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropColumn('cancelled_at');
        });
        DB::table('rental_projects')->whereNull('pickup_fee_cents')->update(['pickup_fee_cents' => 2500]);
        Schema::table('rental_projects', function (Blueprint $table): void {
            $table->dropColumn('description');
            $table->unsignedBigInteger('pickup_fee_cents')->nullable(false)->default(2500)->change();
            $table->boolean('show_on_home')->default(false)->change();
            $table->unsignedSmallInteger('days')->default(null)->change();
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rental_applications', function (Blueprint $table): void {
            $table->string('submission_ip', 45)->nullable();
            $table->string('submission_country', 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('rental_applications', fn (Blueprint $table) => $table->dropColumn(['submission_ip', 'submission_country']));
    }
};

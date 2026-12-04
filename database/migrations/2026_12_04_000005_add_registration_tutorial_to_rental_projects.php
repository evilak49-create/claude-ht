<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rental_projects', function (Blueprint $table): void {
            $table->foreignId('registration_tutorial_id')->nullable()->constrained('help_articles')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('rental_projects', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('registration_tutorial_id');
        });
    }
};

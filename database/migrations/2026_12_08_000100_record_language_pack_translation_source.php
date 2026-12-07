<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('content_sources', function (Blueprint $table): void {
            $table->string('pack_source_locale', 16)->nullable();
            $table->text('pack_source_text')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('content_sources', function (Blueprint $table): void {
            $table->dropColumn(['pack_source_locale', 'pack_source_text']);
        });
    }
};

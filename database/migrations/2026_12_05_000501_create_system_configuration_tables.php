<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('system_configurations', function (Blueprint $table): void {
            $table->string('key', 80)->primary();
            $table->text('value');
            $table->timestamps();
        });
        Schema::create('storage_profiles', function (Blueprint $table): void {
            $table->id();
            $table->string('provider', 32)->index();
            $table->text('settings');
            $table->timestamp('tested_at');
            $table->timestamps();
        });
        Schema::create('cloud_assets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('storage_profile_id')->constrained();
            $table->string('object_key', 255);
            $table->string('url', 1024);
            $table->string('url_hash', 64)->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cloud_assets');
        Schema::dropIfExists('storage_profiles');
        Schema::dropIfExists('system_configurations');
    }
};

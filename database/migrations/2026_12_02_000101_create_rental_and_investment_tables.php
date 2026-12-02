<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rental_projects', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('icon_url', 2048)->nullable();
            $table->unsignedBigInteger('cost_cents')->default(0);
            $table->unsignedBigInteger('daily_cents');
            $table->unsignedSmallInteger('days');
            $table->json('application_fields');
            $table->boolean('is_open')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('investment_projects', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('icon_url', 2048)->nullable();
            $table->unsignedBigInteger('price_cents');
            $table->unsignedBigInteger('daily_cents');
            $table->unsignedSmallInteger('days');
            $table->boolean('is_open')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('rental_applications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('rental_project_id')->constrained()->restrictOnDelete();
            $table->string('project_name');
            $table->string('icon_url', 2048)->nullable();
            $table->unsignedBigInteger('cost_cents');
            $table->unsignedBigInteger('daily_cents');
            $table->unsignedSmallInteger('days');
            $table->unsignedSmallInteger('paid_days')->default(0);
            $table->unsignedBigInteger('received_cents')->default(0);
            $table->text('account_data');
            $table->json('application_fields');
            $table->unsignedInteger('terms_version');
            $table->longText('terms_snapshot')->nullable();
            $table->string('status', 20)->default('pending');
            $table->text('review_reason')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('administrators')->nullOnDelete();
            $table->dateTime('reviewed_at')->nullable();
            $table->dateTime('approved_at')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('next_payout_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'next_payout_at']);
            $table->index(['user_id', 'status', 'id']);
        });

        Schema::create('investment_orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('investment_project_id')->constrained()->restrictOnDelete();
            $table->string('project_name');
            $table->string('icon_url', 2048)->nullable();
            $table->unsignedBigInteger('price_cents');
            $table->unsignedBigInteger('daily_cents');
            $table->unsignedInteger('shares');
            $table->unsignedSmallInteger('days');
            $table->unsignedSmallInteger('paid_days')->default(0);
            $table->unsignedBigInteger('received_cents')->default(0);
            $table->string('status', 20)->default('active');
            $table->text('exception_reason')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('administrators')->nullOnDelete();
            $table->dateTime('next_payout_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'next_payout_at']);
            $table->index(['user_id', 'status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('investment_orders');
        Schema::dropIfExists('rental_applications');
        Schema::dropIfExists('investment_projects');
        Schema::dropIfExists('rental_projects');
    }
};

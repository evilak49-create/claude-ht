<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rental_projects', function (Blueprint $table): void {
            $table->unsignedBigInteger('sale_price_cents')->nullable();
            $table->unsignedBigInteger('pickup_fee_cents')->default(2500);
        });
        Schema::create('shop_orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('rental_project_id')->constrained();
            $table->string('project_name');
            $table->string('icon_url')->nullable();
            $table->unsignedBigInteger('unit_price_cents');
            $table->unsignedBigInteger('pickup_fee_cents');
            $table->unsignedSmallInteger('quantity');
            $table->timestamp('action_deadline');
            $table->timestamps();
        });
        Schema::create('shop_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shop_order_id')->constrained();
            $table->foreignId('rental_application_id')->nullable()->unique()->constrained();
            $table->string('state', 24)->default('owned');
            $table->timestamp('pickup_requested_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->foreignId('delivered_by')->nullable()->constrained('administrators');
            $table->text('delivery_details')->nullable();
            $table->timestamps();
            $table->index(['state', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_items');
        Schema::dropIfExists('shop_orders');
        Schema::table('rental_projects', fn (Blueprint $table) => $table->dropColumn(['sale_price_cents', 'pickup_fee_cents']));
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rental_projects', function (Blueprint $table): void {
            $table->unsignedSmallInteger('minimum_subscription_days')->default(0);
            $table->string('official_mail_domain')->nullable();
            $table->text('subscription_date_pattern')->nullable();
            $table->text('official_invitation_pattern')->nullable();
        });

        Schema::table('rental_applications', function (Blueprint $table): void {
            $table->string('account_email')->nullable();
            $table->string('mailbox_provider', 16)->nullable();
            $table->string('mail_review_result', 16)->nullable();
            $table->string('mail_review_reason')->nullable();
            $table->date('subscription_ends_on')->nullable();
            $table->string('mailbox_reservation', 64)->nullable()->unique();
            $table->text('mailbox_credentials')->nullable();
        });

        Schema::create('rental_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rental_application_id')->unique()->constrained();
            $table->string('email');
            $table->string('provider', 16);
            $table->date('subscription_ends_on')->nullable();
            $table->string('status', 16)->default('idle');
            $table->index(['status', 'subscription_ends_on']);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_accounts');
        Schema::table('rental_applications', function (Blueprint $table): void {
            $table->dropUnique(['mailbox_reservation']);
            $table->dropColumn(['account_email', 'mailbox_provider', 'mail_review_result', 'mail_review_reason', 'subscription_ends_on', 'mailbox_reservation', 'mailbox_credentials']);
        });
        Schema::table('rental_projects', fn (Blueprint $table) => $table->dropColumn([
            'minimum_subscription_days', 'official_mail_domain', 'subscription_date_pattern', 'official_invitation_pattern',
        ]));
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('administrators', function (Blueprint $table): void {
            $table->string('email')->nullable()->change();
            $table->string('role', 32)->default('administrator');
            $table->boolean('enabled')->default(true);
            $table->boolean('must_change_password')->default(false);
            $table->boolean('requires_totp')->default(false);
            $table->text('totp_secret')->nullable();
            $table->unsignedBigInteger('totp_last_step')->nullable();
            $table->unsignedBigInteger('session_version')->default(0);
            $table->json('ip_allowlist')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->ipAddress('last_login_ip')->nullable();
        });
    }

    public function down(): void
    {
        DB::table('administrators')->whereNull('email')->orderBy('id')->eachById(function (object $administrator): void {
            DB::table('administrators')->where('id', $administrator->id)
                ->update(['email' => 'admin-'.$administrator->id.'-'.bin2hex(random_bytes(8)).'@example.invalid']);
        });
        Schema::table('administrators', function (Blueprint $table): void {
            $table->string('email')->nullable(false)->change();
            $table->dropColumn([
                'role', 'enabled', 'must_change_password', 'requires_totp', 'totp_secret', 'totp_last_step',
                'session_version', 'ip_allowlist', 'last_login_at', 'last_login_ip',
            ]);
        });
    }
};

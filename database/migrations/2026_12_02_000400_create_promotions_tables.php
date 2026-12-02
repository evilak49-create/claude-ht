<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promotion_settings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('egg_target_cents');
            $table->unsignedSmallInteger('egg_first_bps');
            $table->unsignedSmallInteger('level_one_bps');
            $table->unsignedSmallInteger('level_two_bps');
            $table->unsignedSmallInteger('level_three_bps');
            $table->timestamps();
        });
        DB::table('promotion_settings')->insert([
            'id' => 1,
            'egg_target_cents' => 1000,
            'egg_first_bps' => 9000,
            'level_one_bps' => 0,
            'level_two_bps' => 0,
            'level_three_bps' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Schema::create('golden_egg_rounds', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->unsignedInteger('number');
            $table->unsignedBigInteger('target_cents');
            $table->unsignedSmallInteger('first_bps');
            $table->unsignedBigInteger('progress_cents')->default(0);
            $table->unsignedInteger('chances')->default(0);
            $table->timestamp('completed_at')->nullable()->index();
            $table->timestamps();
            $table->unique(['user_id', 'number']);
        });
        Schema::create('golden_egg_invites', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('invitee_id')->unique()->constrained('users');
            $table->foreignId('round_id')->constrained('golden_egg_rounds');
            $table->timestamp('created_at');
        });
        Schema::create('golden_egg_smashes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('round_id')->constrained('golden_egg_rounds');
            $table->string('request_id', 64);
            $table->unsignedBigInteger('awarded_cents');
            $table->unsignedBigInteger('progress_cents');
            $table->unsignedBigInteger('credited_cents');
            $table->timestamp('created_at');
            $table->unique(['user_id', 'request_id']);
        });

        Schema::create('invitation_tiers', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 16);
            $table->unsignedInteger('position');
            $table->unsignedInteger('target');
            $table->unsignedBigInteger('reward_cents');
            $table->timestamps();
            $table->unique(['kind', 'position']);
        });
        Schema::create('invitation_qualifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('inviter_id')->constrained('users');
            $table->foreignId('invitee_id')->constrained('users');
            $table->string('kind', 16);
            $table->timestamp('qualified_at');
            $table->unique(['invitee_id', 'kind']);
            $table->index(['inviter_id', 'kind', 'id']);
        });
        Schema::create('invitation_claims', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('tier_id')->constrained('invitation_tiers');
            $table->string('kind', 16);
            $table->unsignedInteger('tier_position');
            $table->unsignedBigInteger('last_qualification_id');
            $table->unsignedBigInteger('credited_cents');
            $table->timestamp('created_at');
            $table->unique(['user_id', 'tier_id']);
            $table->index(['user_id', 'kind', 'tier_position']);
        });

        Schema::create('agent_contests', function (Blueprint $table): void {
            $table->id();
            $table->string('number', 40)->unique();
            $table->dateTime('starts_at')->unique();
            $table->dateTime('ends_at')->unique();
            $table->dateTime('next_starts_at');
            $table->unsignedBigInteger('prize_cents');
            $table->string('first_filler_phone', 40);
            $table->string('second_filler_phone', 40);
            $table->string('third_filler_phone', 40);
            $table->dateTime('settled_at')->nullable()->index();
            $table->timestamps();
        });
        Schema::create('agent_contest_rankings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('contest_id')->constrained('agent_contests');
            $table->foreignId('user_id')->nullable()->constrained();
            $table->unsignedInteger('rank');
            $table->string('phone', 40);
            $table->unsignedInteger('activated_count');
            $table->unsignedBigInteger('prize_cents');
            $table->timestamp('claimed_at')->nullable();
            $table->unique(['contest_id', 'rank']);
            $table->unique(['contest_id', 'user_id']);
        });

        Schema::create('commission_claims', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->string('request_id', 64);
            $table->unsignedBigInteger('credited_cents');
            $table->timestamp('created_at');
            $table->unique(['user_id', 'request_id']);
        });
        Schema::create('team_commissions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('downline_id')->constrained('users');
            $table->foreignId('entry_id')->constrained('wallet_entries');
            $table->unsignedTinyInteger('level');
            $table->unsignedSmallInteger('rate_bps');
            $table->unsignedBigInteger('base_cents');
            $table->unsignedBigInteger('amount_cents');
            $table->foreignId('claim_id')->nullable()->constrained('commission_claims');
            $table->timestamp('created_at');
            $table->unique(['user_id', 'entry_id']);
            $table->index(['user_id', 'claim_id']);
            $table->index(['user_id', 'downline_id']);
        });
    }

    public function down(): void
    {
        foreach ([
            'team_commissions', 'commission_claims', 'agent_contest_rankings', 'agent_contests',
            'invitation_claims', 'invitation_qualifications', 'invitation_tiers',
            'golden_egg_smashes', 'golden_egg_invites', 'golden_egg_rounds', 'promotion_settings',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

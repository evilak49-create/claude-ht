<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $defaults = [
            'contest.upcoming' => ['未开始', 'Upcoming'],
            'contest.live' => ['进行中', 'Live'],
            'contest.rankingsPending' => ['排名确认中', 'Rankings being confirmed'],
            'contest.settled' => ['已结算', 'Settled'],
            'contest.ended' => ['已结束', 'Ended'],
            'contest.pendingSettlement' => ['待结算', 'Pending settlement'],
            'contest.availableToClaim' => ['可领取', 'Available to claim'],
            'contest.startsIn' => ['距离本期开始', 'Starts in'],
            'contest.endsIn' => ['距离本期结束', 'Ends in'],
            'contest.nextPeriodStartsIn' => ['距离下期开启', 'Next period starts in'],
            'contest.days' => ['天', 'd'],
            'contest.hours' => ['时', 'h'],
            'contest.minutes' => ['分', 'm'],
            'contest.seconds' => ['秒', 's'],
            'contest.prizePool' => ['本期奖金池', 'Prize pool'],
            'contest.noPrize' => ['本期无奖金', 'No prize this period'],
            'contest.inviteToCompete' => ['邀请好友激活出租账号，参与排名', 'Invite friends to activate rental accounts and compete'],
            'contest.vacant' => ['空缺', 'Vacant'],
            'contest.rank' => ['排名', 'Rank'],
            'contest.participant' => ['参赛账号', 'Participant'],
            'contest.activations' => ['有效激活', 'Activations'],
            'contest.noRankedParticipants' => ['暂无人上榜', 'No one ranked yet'],
            'contest.scheduleAndRules' => ['本期安排与规则', 'Schedule and rules'],
            'contest.period' => ['赛期', 'Period'],
            'contest.activationRule' => ['按本期邀请的有效激活人数排名。', 'Ranking is based on eligible activations from your referrals this period.'],
        ];
        $timestamp = now();
        foreach (['zh-CN', 'en'] as $index => $code) {
            $language = DB::table('content_languages')->where('code', $code)->first();
            $pack = json_decode($language->pack, true, flags: JSON_THROW_ON_ERROR);
            $pack += array_map(fn (array $pair) => $pair[$index], $defaults);
            DB::table('content_languages')->where('code', $code)->update([
                'pack' => json_encode($pack, JSON_THROW_ON_ERROR),
                'pack_version' => $language->pack_version + 1,
                'updated_at' => $timestamp,
            ]);
            if ($code !== 'zh-CN') {
                continue;
            }
            foreach (array_keys($defaults) as $key) {
                DB::table('content_sources')->insertOrIgnore([
                    'key' => "pack.$key", 'source_text' => $pack[$key], 'version' => 1,
                    'created_at' => $timestamp, 'updated_at' => $timestamp,
                ]);
            }
        }
    }

    public function down(): void
    {
        // Retain administrator edits and language pack entries on rollback.
    }
};

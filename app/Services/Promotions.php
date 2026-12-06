<?php

namespace App\Services;

use App\Models\InvitationTier;
use App\Models\PromotionSetting;
use App\Models\User;
use App\Models\WalletEntry;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

class Promotions
{
    public function __construct(private readonly Wallet $wallet) {}

    public function registered(User $member): void
    {
        if (! $member->inviter_id) {
            return;
        }

        DB::transaction(function () use ($member): void {
            $inviter = $this->lockUser($member->inviter_id);
            $round = $this->currentEggRound($inviter->id);
            $added = DB::table('golden_egg_invites')->insertOrIgnore([
                'invitee_id' => $member->id,
                'round_id' => $round->id,
                'created_at' => now(),
            ]);
            if ($added) {
                DB::table('golden_egg_rounds')->where('id', $round->id)->increment('chances', 1, ['updated_at' => now()]);
            }
        }, 3);
    }

    public function eggOverview(User $user): array
    {
        $round = DB::table('golden_egg_rounds')->where('user_id', $user->id)
            ->whereNull('completed_at')->latest('number')->first();

        return [
            'egg_chances' => (int) ($round->chances ?? 0) + (int) $this->hasRoundFreeSmash($round)
                + (int) ($user->golden_egg_daily_used_on !== $this->eggDay()),
            'egg_target_cents' => (int) ($round->target_cents ?? max(2, PromotionSetting::current()->egg_target_cents)),
        ];
    }

    public function egg(User $user): array
    {
        $round = DB::transaction(function () use ($user): array {
            $member = $this->lockUser($user->id);

            return $this->eggRoundData($this->currentEggRound($user->id), $member->golden_egg_daily_used_on !== $this->eggDay());
        }, 3);

        $winners = DB::table('golden_egg_rounds')
            ->join('users', 'users.id', '=', 'golden_egg_rounds.user_id')
            ->whereNotNull('golden_egg_rounds.completed_at')->orderByDesc('golden_egg_rounds.completed_at')
            ->orderByDesc('golden_egg_rounds.id')->limit(20)
            ->get(['users.phone', 'target_cents', 'completed_at'])
            ->map(fn (stdClass $winner): array => [
                'phone' => (new User(['phone' => $winner->phone]))->maskedPhone(),
                'credited_cents' => (int) $winner->target_cents,
                'won_at' => $this->timestamp($winner->completed_at),
            ]);

        return [
            'round' => $round,
            'recent_winners' => $winners,
            'invite_url' => $user->inviteUrl(),
        ];
    }

    public function smash(User $user, string $requestId): array
    {
        return DB::transaction(function () use ($user, $requestId): array {
            $member = $this->lockUser($user->id);
            $day = $this->eggDay();
            $dailyAvailable = $member->golden_egg_daily_used_on !== $day;
            $smash = DB::table('golden_egg_smashes')->where('user_id', $user->id)->where('request_id', $requestId)->first();
            if (! $smash) {
                $round = $this->currentEggRound($user->id);
                $roundFree = $this->hasRoundFreeSmash($round);
                if (! $roundFree && ! $dailyAvailable && (int) $round->chances === 0) {
                    throw ValidationException::withMessages(['round' => 'No golden egg chances remain.']);
                }

                $remaining = $round->target_cents - $round->progress_cents;
                $rate = (int) $round->progress_cents === 0
                    ? random_int($round->first_bps, $round->first_max_bps)
                    : random_int($round->later_min_bps, $round->later_max_bps);
                $awarded = max(1, min($remaining, $this->applyRate($remaining, $rate)));
                if ($roundFree) {
                    // An unlimited sequence of round-start smashes must not generate payouts.
                    $awarded = min($awarded, $remaining - 1);
                }
                $progress = $round->progress_cents + $awarded;
                $complete = $progress === (int) $round->target_cents;
                $smash = (object) [
                    'user_id' => $user->id,
                    'round_id' => $round->id,
                    'request_id' => $requestId,
                    'awarded_cents' => $awarded,
                    'progress_cents' => $progress,
                    'credited_cents' => $complete ? $progress : 0,
                    'created_at' => now(),
                ];
                DB::table('golden_egg_rounds')->where('id', $round->id)->update([
                    'progress_cents' => $progress,
                    'chances' => $complete ? 0 : $round->chances - (int) (! $roundFree && ! $dailyAvailable),
                    'completed_at' => $complete ? now() : null,
                    'updated_at' => now(),
                ]);
                if (! $roundFree && $dailyAvailable) {
                    $member->forceFill(['golden_egg_daily_used_on' => $day])->save();
                    $dailyAvailable = false;
                }
                if ($complete) {
                    $this->wallet->credit($user->id, $progress, 'activity_reward', "golden-egg:{$round->id}", [
                        'activity_kind' => 'golden_egg',
                    ]);
                }
                DB::table('golden_egg_smashes')->insert((array) $smash);
            }

            $credited = (int) $smash->credited_cents;

            return [
                'awarded_cents' => (int) $smash->awarded_cents,
                'progress_cents' => (int) $smash->progress_cents,
                'credited_cents' => $credited,
                'balance_cents' => (int) $user->fresh()->balance_cents,
                'completed_round' => $credited > 0
                    ? $this->eggRoundData(DB::table('golden_egg_rounds')->find($smash->round_id))
                    : null,
                'round' => $this->eggRoundData($this->currentEggRound($user->id), $dailyAvailable),
            ];
        }, 3);
    }

    public function inviteQualified(User $member, string $kind): void
    {
        if (! $member->inviter_id) {
            return;
        }

        DB::transaction(function () use ($member, $kind): void {
            $this->lockUser($member->inviter_id);
            DB::table('invitation_qualifications')->insertOrIgnore([
                'inviter_id' => $member->inviter_id,
                'invitee_id' => $member->id,
                'kind' => $kind,
                'qualified_at' => now(),
            ]);
        }, 3);
    }

    public function tasks(User $user): array
    {
        $tierCounts = InvitationTier::query()->selectRaw('kind, COUNT(*) AS total')->groupBy('kind')->pluck('total', 'kind');

        return [
            'rental' => [...$this->task($user, 'rental'), 'total_tiers' => (int) ($tierCounts['rental'] ?? 0)],
            'purchase' => [...$this->task($user, 'purchase'), 'total_tiers' => (int) ($tierCounts['purchase'] ?? 0)],
            'invite_url' => $user->inviteUrl(),
        ];
    }

    public function saveInvitationTier(array $data, ?InvitationTier $record = null): InvitationTier
    {
        return DB::transaction(function () use ($data, $record): InvitationTier {
            if ($record) {
                $tier = InvitationTier::query()->lockForUpdate()->findOrFail($record->id);
                if (DB::table('invitation_claims')->where('tier_id', $tier->id)->exists()) {
                    throw ValidationException::withMessages(['data.target' => 'Members have already claimed this tier.']);
                }
            } else {
                PromotionSetting::query()->whereKey(1)->lockForUpdate()->sole();
                $tier = new InvitationTier([
                    'kind' => $data['kind'],
                    'position' => 1 + (int) InvitationTier::query()->where('kind', $data['kind'])->max('position'),
                ]);
            }
            $tier->fill(['target' => $data['target'], 'reward_cents' => $data['reward_cents']])->save();

            return $tier;
        }, 3);
    }

    public function completedInvitationTier(InvitationTier $tier): Builder
    {
        $previousPosition = (int) InvitationTier::query()->where('kind', $tier->kind)
            ->where('position', '<', $tier->position)->max('position');
        $latestClaim = DB::table('invitation_claims')->where('kind', $tier->kind)->groupBy('user_id')
            ->selectRaw('user_id, MAX(tier_position) AS tier_position, MAX(last_qualification_id) AS last_qualification_id');
        $claimable = DB::table('invitation_qualifications AS qualifications')
            ->leftJoinSub($latestClaim, 'claims', 'claims.user_id', '=', 'qualifications.inviter_id')
            ->where('qualifications.kind', $tier->kind)
            ->whereRaw('COALESCE(claims.tier_position, 0) = ?', [$previousPosition])
            ->whereRaw('qualifications.id > COALESCE(claims.last_qualification_id, 0)')
            ->groupBy('qualifications.inviter_id')->havingRaw('COUNT(*) >= ?', [$tier->target])
            ->selectRaw('qualifications.inviter_id AS user_id, NULL AS created_at, NULL AS credited_cents');
        $claimed = DB::table('invitation_claims')->where('tier_id', $tier->id)->select(['user_id', 'created_at', 'credited_cents']);

        return DB::query()->fromSub($claimed->unionAll($claimable), 'progress');
    }

    public function claimTask(User $user, string $kind, int $tierId): array
    {
        return DB::transaction(function () use ($user, $kind, $tierId): array {
            $this->lockUser($user->id);
            $claim = DB::table('invitation_claims')->where('user_id', $user->id)->where('kind', $kind)->where('tier_id', $tierId)->first();
            if ($claim) {
                $credited = (int) $claim->credited_cents;
            } else {
                $task = $this->task($user, $kind, true);
                if ($task['tier_id'] !== $tierId || $task['status'] !== 'claimable') {
                    throw ValidationException::withMessages(['tier_id' => 'This invitation tier cannot be claimed.']);
                }

                $credited = $task['reward_cents'];
                DB::table('invitation_claims')->insert([
                    'user_id' => $user->id,
                    'tier_id' => $tierId,
                    'kind' => $kind,
                    'tier_position' => $task['position'],
                    'last_qualification_id' => $this->qualifications($user, $kind)->max('id'),
                    'credited_cents' => $credited,
                    'created_at' => now(),
                ]);
                $this->wallet->credit($user->id, $credited, 'activity_reward', "invite-task:{$tierId}", [
                    'activity_kind' => 'invite_task',
                ]);
            }

            return [
                'credited_cents' => $credited,
                'balance_cents' => (int) $user->fresh()->balance_cents,
                'tasks' => $this->tasks($user),
            ];
        }, 3);
    }

    public function accrueCommission(WalletEntry $entry): void
    {
        if ($entry->amount_cents <= 0 || $entry->type !== 'rental') {
            return;
        }

        $rates = PromotionSetting::current()->commissionRates();
        DB::transaction(function () use ($entry, $rates): void {
            $member = User::query()->findOrFail($entry->user_id);
            $seen = [$member->id];
            foreach ($rates as $level => $rate) {
                if (! $member->inviter_id || in_array($member->inviter_id, $seen, true)) {
                    break;
                }
                $member = $this->lockUser($member->inviter_id);
                $seen[] = $member->id;
                DB::table('team_commissions')->insertOrIgnore([
                    'user_id' => $member->id,
                    'downline_id' => $entry->user_id,
                    'entry_id' => $entry->id,
                    'level' => $level,
                    'rate_bps' => $rate,
                    'base_cents' => $entry->amount_cents,
                    'amount_cents' => $this->applyRate($entry->amount_cents, $rate),
                    'created_at' => now(),
                ]);
            }
        }, 3);
    }

    public function team(User $user, int $level): array
    {
        $query = User::query()->where('inviter_id', $user->id);
        $asOf = now();
        $total = 0;
        $levels = [];
        $levelTotals = [];
        foreach ([1, 2, 3] as $depth) {
            $levels[$depth] = clone $query;
            $count = $query->count();
            $activeCount = $count === 0 ? 0 : $this->activeTeamMembers(clone $query, $asOf)->count();
            $levelTotals[$depth] = ['total_members' => $count, 'active_members' => $activeCount];
            $total += $count;
            $query = User::query()->whereIn('inviter_id', $query->select('id'));
        }

        $members = $levels[$level]->orderByDesc('created_at')->orderByDesc('id')->paginate(30);
        $ids = $members->getCollection()->pluck('id');
        $sums = DB::table('team_commissions')->where('user_id', $user->id)->whereIn('downline_id', $ids)
            ->groupBy('downline_id')->selectRaw('downline_id, SUM(amount_cents) AS total')->pluck('total', 'downline_id');
        $active = $this->activeTeamMembers(User::query()->whereIn('id', $ids), $asOf)->pluck('id')->flip();

        return [
            'total_members' => $total,
            'level_totals' => $levelTotals,
            'level' => $level,
            'claimable_cents' => (int) $this->pendingCommissions($user)->sum('amount_cents'),
            'rates_bps' => PromotionSetting::current()->commissionRates(),
            'members' => $members->getCollection()->map(fn (User $member): array => [
                'phone' => $member->maskedPhone(),
                'registered_at' => $member->created_at?->toISOString(),
                'active' => $active->has($member->id),
                'commission_cents' => (int) ($sums[$member->id] ?? 0),
            ]),
            'pagination' => [
                'page' => $members->currentPage(),
                'per_page' => $members->perPage(),
                'total' => $members->total(),
                'last_page' => $members->lastPage(),
            ],
        ];
    }

    private function activeTeamMembers(EloquentBuilder $query, Carbon $asOf): EloquentBuilder
    {
        $rentals = DB::table('rental_applications')->selectRaw('1')
            ->whereColumn('rental_applications.user_id', 'users.id')
            ->where('status', 'active')->where('expires_at', '>', $asOf);
        return $query->whereExists($rentals);
    }

    public function claimCommission(User $user, string $requestId): array
    {
        return DB::transaction(function () use ($user, $requestId): array {
            $this->lockUser($user->id);
            $claim = DB::table('commission_claims')->where('user_id', $user->id)->where('request_id', $requestId)->first();
            $pending = $this->pendingCommissions($user);
            if ($claim) {
                $credited = (int) $claim->credited_cents;
            } else {
                $credited = (int) $pending->sum('amount_cents');
                if ($credited === 0) {
                    throw ValidationException::withMessages(['request_id' => 'There is no commission to claim.']);
                }
                $claimId = DB::table('commission_claims')->insertGetId([
                    'user_id' => $user->id,
                    'request_id' => $requestId,
                    'credited_cents' => $credited,
                    'created_at' => now(),
                ]);
                $pending->update(['claim_id' => $claimId]);
                $this->wallet->credit($user->id, $credited, 'commission', "team-claim:{$claimId}");
            }

            return [
                'credited_cents' => $credited,
                'balance_cents' => (int) $user->fresh()->balance_cents,
                'claimable_cents' => (int) $this->pendingCommissions($user)->sum('amount_cents'),
            ];
        }, 3);
    }

    private function task(User $user, string $kind, bool $lockTier = false): array
    {
        $lastClaim = DB::table('invitation_claims')->where('user_id', $user->id)->where('kind', $kind)
            ->orderByDesc('tier_position')->first();
        $tierQuery = InvitationTier::query()->where('kind', $kind)
            ->where('position', '>', $lastClaim->tier_position ?? 0)->orderBy('position');
        $tier = ($lockTier ? $tierQuery->lockForUpdate() : $tierQuery)->first();
        if (! $tier) {
            return [
                'tier_id' => null,
                'position' => null,
                'progress' => 0,
                'target' => null,
                'reward_cents' => null,
                'status' => $lastClaim ? 'completed' : 'unconfigured',
            ];
        }
        $target = (int) $tier->target;
        $progress = $this->qualifications($user, $kind)->where('id', '>', $lastClaim->last_qualification_id ?? 0)->count();

        return [
            'tier_id' => $tier->id,
            'position' => (int) $tier->position,
            'progress' => min($target, $progress),
            'target' => $target,
            'reward_cents' => (int) $tier->reward_cents,
            'status' => $progress >= $target ? 'claimable' : 'in_progress',
        ];
    }

    private function qualifications(User $user, string $kind): Builder
    {
        return DB::table('invitation_qualifications')->where('inviter_id', $user->id)->where('kind', $kind);
    }

    private function pendingCommissions(User $user): Builder
    {
        return DB::table('team_commissions')->where('user_id', $user->id)->whereNull('claim_id')->where('amount_cents', '>', 0);
    }

    private function lockUser(int $userId): User
    {
        return User::query()->lockForUpdate()->findOrFail($userId);
    }

    private function currentEggRound(int $userId): stdClass
    {
        $rounds = DB::table('golden_egg_rounds');
        $previous = (clone $rounds)->where('user_id', $userId)->orderByDesc('number')->first();
        if ($previous && ! $previous->completed_at) {
            return $previous;
        }
        $settings = PromotionSetting::current();
        $id = $rounds->insertGetId([
            'user_id' => $userId,
            'number' => ($previous->number ?? 0) + 1,
            'target_cents' => max(2, $settings->egg_target_cents),
            'first_bps' => $settings->egg_first_bps,
            'first_max_bps' => max($settings->egg_first_bps, $settings->egg_first_max_bps),
            'later_min_bps' => $settings->egg_later_min_bps,
            'later_max_bps' => $settings->egg_later_max_bps,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $rounds->find($id);
    }

    private function eggDay(): string
    {
        return Carbon::now(BusinessCalendar::TIMEZONE)->toDateString();
    }

    private function hasRoundFreeSmash(?stdClass $round): bool
    {
        return $round === null || ((int) $round->progress_cents === 0 && (int) $round->target_cents > 1);
    }

    private function eggRoundData(stdClass $round, bool $dailyAvailable = false): array
    {
        return [
            'id' => (int) $round->id,
            'number' => (int) $round->number,
            'target_cents' => (int) $round->target_cents,
            'progress_cents' => (int) $round->progress_cents,
            'chances' => $round->completed_at ? 0 : (int) $round->chances
                + (int) $this->hasRoundFreeSmash($round) + (int) $dailyAvailable,
            'status' => $round->completed_at ? 'completed' : 'in_progress',
        ];
    }

    private function applyRate(int $cents, int $basisPoints): int
    {
        return intdiv($cents, 10000) * $basisPoints + intdiv(($cents % 10000) * $basisPoints + 5000, 10000);
    }

    private function timestamp(string $value): string
    {
        return Carbon::parse($value)->toISOString();
    }
}

<?php

namespace App\Services;

use App\Models\AgentContest;
use App\Models\PromotionSetting;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

class AgentContests
{
    public function __construct(private readonly Wallet $wallet) {}

    public function show(User $user, ?AgentContest $contest = null): array
    {
        $now = now();
        $contest ??= AgentContest::query()->where('starts_at', '<=', $now)->latest('starts_at')->first()
            ?? AgentContest::query()->oldest('starts_at')->first();
        if (! $contest) {
            return ['status' => 'unconfigured', 'contest' => null, 'podium' => [], 'rankings' => [], 'my_rank' => null];
        }
        $status = match (true) {
            $now->lt($contest->starts_at) => 'upcoming',
            $now->lt($contest->ends_at) => 'active',
            ! $contest->settled_at => 'confirming',
            $now->lt($contest->next_starts_at) => 'settled',
            default => 'closed',
        };
        $prizes = $contest->prizes();
        $rankings = match (true) {
            $contest->settled_at !== null => $this->storedRankings($contest)->orderBy('rank')->get()->all(),
            $status === 'active' => $this->liveRankings($contest, $now, false),
            default => [],
        };
        $myRow = collect($rankings)->first(fn (stdClass $row): bool => (int) $row->user_id === $user->id);
        $myRank = $myRow ? [
            ...$this->rankData($myRow),
            'claim_status' => match (true) {
                $myRow->claimed_at !== null => 'claimed',
                (int) $myRow->prize_cents === 0 => 'none',
                ! $contest->settled_at => 'pending',
                $now->lt($contest->next_starts_at) => 'claimable',
                default => 'expired',
            },
        ] : null;

        return [
            'status' => $status,
            'contest' => [
                'id' => $contest->id,
                'number' => $contest->number,
                'starts_at' => $contest->starts_at->toISOString(),
                'ends_at' => $contest->ends_at->toISOString(),
                'next_starts_at' => $contest->next_starts_at->toISOString(),
                'settled_at' => $contest->settled_at?->toISOString(),
                'prize_cents' => (int) $contest->prize_cents,
            ],
            'podium' => array_map(function (int $rank) use ($rankings, $prizes): array {
                $row = $rankings[$rank - 1] ?? null;

                return $row ? $this->rankData($row) : [
                    'rank' => $rank,
                    'phone' => null,
                    'activated_count' => null,
                    'prize_cents' => $prizes[$rank],
                ];
            }, [1, 2, 3]),
            'rankings' => array_map($this->rankData(...), $rankings),
            'my_rank' => $myRank,
        ];
    }

    public function settleDue(): int
    {
        $settled = 0;
        AgentContest::query()->where('ends_at', '<=', now())->whereNull('settled_at')
            ->eachById(function (AgentContest $contest) use (&$settled): void {
                $settled += (int) $this->settle($contest->id);
            });

        return $settled;
    }

    public function settle(int $contestId): bool
    {
        return DB::transaction(function () use ($contestId): bool {
            $contest = AgentContest::query()->lockForUpdate()->findOrFail($contestId);
            if ($contest->settled_at || now()->lt($contest->ends_at)) {
                return false;
            }
            $rows = $this->liveRankings($contest, $contest->ends_at, true);
            foreach (array_chunk($rows, 200) as $chunk) {
                DB::table('agent_contest_rankings')->insert(array_map(fn (stdClass $row): array => (array) $row, $chunk));
            }
            $contest->update(['settled_at' => now()]);

            return true;
        }, 3);
    }

    public function claim(User $user, AgentContest $contest): array
    {
        return DB::transaction(function () use ($user, $contest): array {
            User::query()->lockForUpdate()->findOrFail($user->id);
            $contest = $contest->fresh();
            $query = $this->storedRankings($contest)->where('user_id', $user->id);
            $row = $query->lockForUpdate()->first();
            $credited = (int) ($row->prize_cents ?? 0);
            if ($credited === 0 || (! $row->claimed_at && (! $contest->settled_at || now()->gte($contest->next_starts_at)))) {
                throw ValidationException::withMessages(['contest' => 'This contest prize cannot be claimed.']);
            }

            if (! $row->claimed_at) {
                $this->wallet->credit($user->id, $credited, 'activity_reward', "agent-contest:{$contest->id}", [
                    'activity_kind' => 'agent_contest',
                ]);
                $query->update(['claimed_at' => now()]);
            }

            return [
                'credited_cents' => $credited,
                'balance_cents' => (int) $user->fresh()->balance_cents,
                'claim_status' => 'claimed',
                'contest_id' => $contest->id,
            ];
        }, 3);
    }

    public function saveConfiguration(array $data, ?AgentContest $record = null): AgentContest
    {
        return DB::transaction(function () use ($data, $record): AgentContest {
            PromotionSetting::query()->whereKey(1)->lockForUpdate()->sole();
            $contest = $record
                ? AgentContest::query()->lockForUpdate()->findOrFail($record->id)
                : new AgentContest;
            $start = Carbon::parse($data['starts_at']);
            $end = Carbon::parse($data['ends_at']);
            $nextStart = Carbon::parse($data['next_starts_at']);
            if ($start->lte(now()) || ($contest->exists && $contest->starts_at->lte(now()))) {
                throw ValidationException::withMessages(['data.starts_at' => 'Adjust the configuration before the contest starts.']);
            }
            if ($end->lte($start) || $nextStart->lte($end)) {
                throw ValidationException::withMessages(['data.ends_at' => 'Configure start, end, and next start in chronological order.']);
            }
            $others = AgentContest::query()->when($contest->exists, fn ($query) => $query->whereKeyNot($contest->id));
            if ((clone $others)->where('starts_at', $start)->exists()) {
                throw ValidationException::withMessages(['data.starts_at' => 'Another contest starts at this time.']);
            }
            $previous = (clone $others)->where('starts_at', '<', $start)->latest('starts_at')->first();
            $next = (clone $others)->where('starts_at', '>', $start)->oldest('starts_at')->first();
            if ($previous && ($start->lt($previous->next_starts_at)
                || ($previous->next_starts_at->isFuture() && ! $previous->next_starts_at->eq($start)))) {
                throw ValidationException::withMessages(['data.starts_at' => 'Match the previous contest’s configured next start.']);
            }
            if ($next && ! $next->starts_at->eq($nextStart)) {
                throw ValidationException::withMessages(['data.next_starts_at' => 'Match the already scheduled next contest.']);
            }
            $contest->fill($data)->save();

            return $contest;
        }, 3);
    }

    private function liveRankings(AgentContest $contest, CarbonInterface $at, bool $closing): array
    {
        $qualifying = DB::table('users AS invitees')->whereNotNull('invitees.inviter_id')
            ->where('invitees.created_at', '>=', $contest->starts_at)
            ->where('invitees.created_at', $closing ? '<' : '<=', $at)
            ->whereExists(function (Builder $rental) use ($at, $closing): void {
                $rental->selectRaw('1')->from('rental_applications')
                    ->whereColumn('rental_applications.user_id', 'invitees.id')
                    ->whereIn('status', ['active', 'expired'])
                    ->where('approved_at', $closing ? '<' : '<=', $at)
                    ->where('expires_at', '>', $at);
            })
            ->groupBy('invitees.inviter_id')->selectRaw('invitees.inviter_id, COUNT(*) AS activated_count');
        $prizes = $contest->prizes();
        $rankings = DB::table('users AS agents')->joinSub($qualifying, 'qualifying', 'agents.id', '=', 'qualifying.inviter_id')
            ->orderByDesc('qualifying.activated_count')->orderBy('agents.created_at')->orderBy('agents.id')
            ->get(['agents.id', 'agents.phone', 'qualifying.activated_count'])
            ->map(fn (stdClass $agent, int $index): stdClass => (object) [
                'contest_id' => $contest->id,
                'rank' => $index + 1,
                'user_id' => $agent->id,
                'phone' => (new User(['phone' => $agent->phone]))->maskedPhone() ?? '****',
                'activated_count' => (int) $agent->activated_count,
                'prize_cents' => $prizes[$index + 1] ?? 0,
                'claimed_at' => null,
            ])->all();

        $fillers = [1 => $contest->first_filler_phone, 2 => $contest->second_filler_phone, 3 => $contest->third_filler_phone];
        for ($rank = count($rankings) + 1; $rank <= 3; $rank++) {
            $rankings[] = (object) [
                'contest_id' => $contest->id,
                'rank' => $rank,
                'user_id' => null,
                'phone' => $fillers[$rank],
                'activated_count' => 0,
                'prize_cents' => $prizes[$rank],
                'claimed_at' => null,
            ];
        }

        return $rankings;
    }

    private function storedRankings(AgentContest $contest): Builder
    {
        return DB::table('agent_contest_rankings')->where('contest_id', $contest->id);
    }

    private function rankData(stdClass $row): array
    {
        return [
            'rank' => (int) $row->rank,
            'phone' => $row->phone,
            'activated_count' => (int) $row->activated_count,
            'prize_cents' => (int) $row->prize_cents,
        ];
    }
}

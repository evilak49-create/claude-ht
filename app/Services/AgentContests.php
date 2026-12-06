<?php

namespace App\Services;

use App\Models\AgentContest;
use App\Models\AgentContestVirtualEntry;
use App\Models\PromotionSetting;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

class AgentContests
{
    public function __construct(private readonly Wallet $wallet) {}

    public function show(User $user, ?AgentContest $contest = null): array
    {
        $now = now();
        $contest ??= $this->currentContest($now);
        if (! $contest) {
            return ['status' => 'unconfigured', 'contest' => null, 'podium' => [], 'rankings' => [], 'my_rank' => null];
        }
        $claimDeadline = $contest->claimDeadline();
        $status = $this->status($contest, $now, $claimDeadline);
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
                $claimDeadline === null || $now->lt($claimDeadline) => 'claimable',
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
                'next_starts_at' => $claimDeadline?->toISOString(),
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

    public function summary(): array
    {
        $now = now();
        $contest = $this->currentContest($now);

        return [
            'status' => $contest ? $this->status($contest, $now, $contest->claimDeadline()) : 'unconfigured',
            'contest' => $contest ? ['number' => $contest->number, 'prize_cents' => (int) $contest->prize_cents] : null,
        ];
    }

    private function currentContest(CarbonInterface $now): ?AgentContest
    {
        return AgentContest::query()->where('starts_at', '<=', $now)->latest('starts_at')->first()
            ?? AgentContest::query()->oldest('starts_at')->first();
    }

    private function status(AgentContest $contest, CarbonInterface $now, ?CarbonInterface $claimDeadline): string
    {
        return match (true) {
            $now->lt($contest->starts_at) => 'upcoming',
            $now->lt($contest->ends_at) => 'active',
            ! $contest->settled_at => 'confirming',
            $claimDeadline === null || $now->lt($claimDeadline) => 'settled',
            default => 'closed',
        };
    }

    public function settleDue(): int
    {
        $settled = 0;
        AgentContest::query()->where('starts_at', '<=', now())->where('ends_at', '>', now())
            ->eachById(fn (AgentContest $contest) => $this->advanceVirtualEntries($contest, now()));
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
            $deadline = $contest->claimDeadline();
            if ($credited === 0 || (! $row->claimed_at && (! $contest->settled_at || ($deadline && now()->gte($deadline))))) {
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
            if ($start->lte(now()) || ($contest->exists && $contest->starts_at->lte(now()))) {
                throw ValidationException::withMessages(['data.starts_at' => 'Adjust the configuration before the contest starts.']);
            }
            if ($end->lte($start)) {
                throw ValidationException::withMessages(['data.ends_at' => '结束时间必须晚于开始时间。']);
            }
            if (! preg_match('/^[1-9][0-9]{0,8}$/D', (string) $data['number'])) {
                throw ValidationException::withMessages(['data.number' => '请填写大于零的顺序期号。']);
            }
            $sequence = (int) $data['number'];
            $shares = [$data['first_prize_bps'], $data['second_prize_bps'], $data['third_prize_bps']];
            if (min($shares) < 0 || array_sum($shares) !== 10000) {
                throw ValidationException::withMessages(['data.third_prize_bps' => '前三名分配比例合计必须为 100%。']);
            }
            $others = AgentContest::query()->when($contest->exists, fn ($query) => $query->whereKeyNot($contest->id));
            if ((clone $others)->where('number', $data['number'])->exists()) {
                throw ValidationException::withMessages(['data.number' => '期号已存在。']);
            }
            $overlaps = (clone $others)->where('starts_at', '<', $end)->where('ends_at', '>', $start)->exists();
            $outOfOrder = (clone $others)->where(function ($query) use ($sequence, $start, $end): void {
                $query->where(fn ($earlier) => $earlier->where('sequence', '<', $sequence)->where('ends_at', '>', $start))
                    ->orWhere(fn ($later) => $later->where('sequence', '>', $sequence)->where('starts_at', '<', $end));
            })->exists();
            if ($overlaps || $outOfOrder) {
                throw ValidationException::withMessages(['data.starts_at' => '各期时间须按期号排列，且不能重叠。']);
            }
            $contest->fill($data)->forceFill(['sequence' => $sequence, 'next_starts_at' => null])->save();

            return $contest;
        }, 3);
    }

    private function liveRankings(AgentContest $contest, CarbonInterface $at, bool $closing): array
    {
        $this->advanceVirtualEntries($contest, $at, $closing);
        $rentalDates = DB::table('rental_applications')
            ->where('approved_at', $closing ? '<' : '<=', $at)->where('expires_at', '>', $at)
            ->where(fn (Builder $rental) => $rental->whereNull('cancelled_at')->orWhere('cancelled_at', '>', $at))
            ->groupBy('user_id')->selectRaw('user_id, MIN(approved_at) AS first_active_at');
        $qualifying = DB::table('users AS invitees')->whereNotNull('invitees.inviter_id')
            ->where('invitees.created_at', '>=', $contest->starts_at)
            ->where('invitees.created_at', $closing ? '<' : '<=', $at)
            ->joinSub($rentalDates, 'active_rentals', 'invitees.id', '=', 'active_rentals.user_id')
            ->groupBy('invitees.inviter_id')
            ->selectRaw('invitees.inviter_id, COUNT(*) AS activated_count, MAX(active_rentals.first_active_at) AS reached_at');
        $prizes = $contest->prizes();
        $agents = DB::table('users AS agents')->joinSub($qualifying, 'qualifying', 'agents.id', '=', 'qualifying.inviter_id')
            ->get(['agents.id', 'agents.phone', 'qualifying.activated_count', 'qualifying.reached_at'])
            ->map(fn (stdClass $agent): stdClass => (object) [
                'id' => (int) $agent->id, 'user_id' => $agent->id,
                'phone' => (new User(['phone' => $agent->phone]))->maskedPhone() ?? '****',
                'activated_count' => (int) $agent->activated_count, 'reached_at' => $agent->reached_at,
            ]);
        $virtual = $contest->virtualEntries()->where('enabled', true)->get()
            ->map(fn (AgentContestVirtualEntry $entry): stdClass => (object) [
                'id' => (int) $entry->id, 'user_id' => null, 'phone' => $entry->phone,
                'activated_count' => (int) $entry->current_count,
                'reached_at' => ($entry->reached_at ?? $contest->starts_at)->toDateTimeString(),
            ]);
        $participants = $agents->concat($virtual);
        $tiedScores = $participants->countBy('activated_count')->filter(fn (int $entries): bool => $entries > 1);
        $tiedAgents = $agents->filter(fn (stdClass $agent): bool => $tiedScores->has($agent->activated_count))->keyBy('id');
        if ($tiedAgents->isNotEmpty()) {
            $this->setFirstAttainedTimes($contest, $at, $closing, $tiedAgents);
        }
        $rankings = $participants->sortBy([
            ['activated_count', 'desc'], ['reached_at', 'asc'], ['id', 'asc'], ['user_id', 'desc'],
        ])->values()
            ->map(fn (stdClass $agent, int $index): stdClass => (object) [
                'contest_id' => $contest->id,
                'rank' => $index + 1,
                'user_id' => $agent->user_id,
                'phone' => $agent->phone,
                'activated_count' => $agent->activated_count,
                'prize_cents' => $prizes[$index + 1] ?? 0,
                'claimed_at' => null,
            ])->all();

        $fillers = [1 => $contest->first_filler_phone, 2 => $contest->second_filler_phone, 3 => $contest->third_filler_phone];
        for ($rank = count($rankings) + 1; $rank <= 3; $rank++) {
            if ($fillers[$rank] === null) {
                break;
            }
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

    public function participantCount(AgentContest $contest): int
    {
        if ($contest->settled_at) {
            return $contest->rankings()->when($contest->sequence === null, fn ($query) => $query->whereNotNull('user_id'))->count();
        }
        if ($contest->starts_at->isFuture()) {
            return 0;
        }

        $closing = $contest->ends_at->lte(now());

        $rows = $this->liveRankings($contest, $closing ? $contest->ends_at : now(), $closing);

        return $contest->sequence === null
            ? count(array_filter($rows, fn (stdClass $row): bool => $row->user_id !== null))
            : count($rows);
    }

    public function displayRankings(AgentContest $contest): array
    {
        if ($contest->starts_at->isFuture() || $contest->settled_at) {
            return [];
        }
        $closing = $contest->ends_at->lte(now());
        $rows = $this->liveRankings($contest, $closing ? $contest->ends_at : now(), $closing);

        return array_map($this->rankData(...), $rows);
    }

    private function setFirstAttainedTimes(AgentContest $contest, CarbonInterface $at, bool $closing, Collection $agents): void
    {
        $events = [];
        DB::table('rental_applications AS rentals')->join('users AS invitees', 'invitees.id', '=', 'rentals.user_id')
            ->whereIn('invitees.inviter_id', $agents->keys())->where('invitees.created_at', '>=', $contest->starts_at)
            ->where('invitees.created_at', $closing ? '<' : '<=', $at)
            ->where('rentals.approved_at', $closing ? '<' : '<=', $at)
            ->where('rentals.expires_at', '>', $contest->starts_at)
            ->select(['invitees.id', 'invitees.inviter_id', 'rentals.approved_at', 'rentals.expires_at', 'rentals.cancelled_at'])
            ->orderBy('rentals.id')->each(function (stdClass $rental) use (&$events, $contest): void {
                $starts = max($rental->approved_at, $contest->starts_at->toDateTimeString());
                $ends = min($rental->expires_at, $rental->cancelled_at ?? $rental->expires_at);
                if ($ends > $starts) {
                    $events[$rental->inviter_id][$starts][$rental->id] = ($events[$rental->inviter_id][$starts][$rental->id] ?? 0) + 1;
                    $events[$rental->inviter_id][$ends][$rental->id] = ($events[$rental->inviter_id][$ends][$rental->id] ?? 0) - 1;
                }
            });

        foreach ($events as $agentId => $timeline) {
            ksort($timeline);
            $active = 0;
            $overlap = [];
            foreach ($timeline as $time => $changes) {
                foreach ($changes as $memberId => $change) {
                    $before = $overlap[$memberId] ?? 0;
                    $after = $before + $change;
                    $overlap[$memberId] = $after;
                    $active += (int) ($after > 0) - (int) ($before > 0);
                }
                if ($active >= $agents[$agentId]->activated_count) {
                    $agents[$agentId]->reached_at = $time;
                    break;
                }
            }
        }
    }

    public function saveVirtualEntry(AgentContest $contest, array $data, ?AgentContestVirtualEntry $entry = null): AgentContestVirtualEntry
    {
        return DB::transaction(function () use ($contest, $data, $entry): AgentContestVirtualEntry {
            $contest = AgentContest::query()->lockForUpdate()->findOrFail($contest->id);
            if ($contest->ends_at->lte(now()) || $contest->settled_at) {
                throw ValidationException::withMessages(['data.phone' => '本期已结束。']);
            }
            $this->advanceVirtualEntries($contest, now());
            $entry = $entry ? $contest->virtualEntries()->lockForUpdate()->findOrFail($entry->id) : new AgentContestVirtualEntry;
            if (! preg_match('/^[+0-9]{0,8}\*{2,}[0-9]{0,8}$/D', $data['phone'])
                || $contest->virtualEntries()->when($entry->exists, fn ($query) => $query->whereKeyNot($entry->id))->where('phone', $data['phone'])->exists()) {
                throw ValidationException::withMessages(['data.phone' => '请填写本期内唯一的脱敏显示号码。']);
            }
            $starts = $contest->starts_at->isFuture() ? $contest->starts_at : now()->toImmutable();
            if (! $entry->exists || $contest->starts_at->isFuture()) {
                $entry->current_count = (int) $data['initial_count'];
                $entry->reached_at = $starts;
            }
            if (! $entry->exists || ! $entry->enabled) {
                $entry->next_update_at = $starts->addHours(2);
            }
            $entry->fill($data)->forceFill(['contest_id' => $contest->id])->save();

            return $entry;
        }, 3);
    }

    private function advanceVirtualEntries(AgentContest $contest, CarbonInterface $at, bool $closing = false): void
    {
        DB::transaction(function () use ($contest, $at, $closing): void {
            $contest->virtualEntries()->where('enabled', true)->where('next_update_at', $closing ? '<' : '<=', $at)
                ->lockForUpdate()->get()->each(function (AgentContestVirtualEntry $entry) use ($at, $closing): void {
                    $next = $entry->next_update_at;
                    while ($closing ? $next->lt($at) : $next->lte($at)) {
                        $increase = $entry->increment_base * random_int(0, 3);
                        if ($increase > 0) {
                            $entry->current_count += $increase;
                            $entry->reached_at = $next;
                        }
                        $entry->last_updated_at = $next;
                        $next = $next->addHours(2);
                    }
                    $entry->next_update_at = $next;
                    $entry->save();
                });
        }, 3);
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

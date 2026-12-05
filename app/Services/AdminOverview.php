<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class AdminOverview
{
    public function summarize(?CarbonImmutable $now = null): array
    {
        $today = ($now ?? CarbonImmutable::now())->setTimezone(BusinessCalendar::TIMEZONE)->startOfDay();

        $deposits = DB::table('deposits')->join('deposit_methods', 'deposit_methods.id', '=', 'deposits.deposit_method_id')
            ->where('deposits.status', 'credited');
        $withdrawals = DB::table('withdrawals')->where('status', 'completed');

        return [
            'registrations' => $this->periods(DB::table('users'), 'created_at', $today),
            'rentals' => $this->periods(DB::table('rental_applications'), 'approved_at', $today),
            'purchases' => $this->periods(DB::table('shop_orders'), 'created_at', $today),
            'deposits' => $this->periods($deposits, 'deposits.credited_at', $today, 'deposit_methods.token', 'deposits.amount_cents'),
            'withdrawals' => $this->periods($withdrawals, 'completed_at', $today, 'token', 'amount_cents'),
            'pending' => [
                'rentals' => DB::table('rental_applications')->where('status', 'pending')->count(),
                'withdrawals' => DB::table('withdrawals')->where('status', 'review')->count(),
            ],
        ];
    }

    private function periods(Builder $query, string $date, CarbonImmutable $today, ?string $token = null, ?string $amount = null): array
    {
        $query = $query->whereNotNull($date);
        $yesterday = $today->subDay()->utc()->toDateTimeString();
        $start = $today->utc()->toDateTimeString();
        $tomorrow = $today->addDay()->utc()->toDateTimeString();
        $windows = [
            'today' => (clone $query)->where($date, '>=', $start)->where($date, '<', $tomorrow),
            'yesterday' => (clone $query)->where($date, '>=', $yesterday)->where($date, '<', $start),
            'total' => $query,
        ];

        return array_map(function (Builder $window) use ($token, $amount): int|array {
            if ($token === null) {
                return $window->count();
            }

            return $window->selectRaw("$token as currency, SUM($amount) as cents")
                ->groupBy('currency')->orderBy('currency')->pluck('cents', 'currency')->map(fn ($value) => (int) $value)->all();
        }, $windows);
    }
}

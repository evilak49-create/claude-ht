<?php

namespace App\Http\Controllers;

use App\Models\RentalApplication;
use App\Models\WalletEntry;
use App\Models\Withdrawal;
use App\Services\BusinessCalendar;
use App\Services\ContentCatalog;
use App\Services\Wallet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MemberWalletController extends Controller
{
    public function home(Request $request, ContentCatalog $content): JsonResponse
    {
        $member = $request->user();
        $income = WalletEntry::query()->where('user_id', $member->id)->whereIn('type', Wallet::INCOME_TYPES);
        $start = BusinessCalendar::dayStart();
        $language = $request->validate(['language' => ['nullable', 'string', 'max:24']])['language'] ?? ContentCatalog::DEFAULT_LANGUAGE;

        return response()->json(['data' => [
            'currency' => 'USD',
            'balance_cents' => $member->balance_cents,
            'active_rental_count' => RentalApplication::query()->where('user_id', $member->id)->where('status', 'active')->count(),
            'today_income_cents' => (int) (clone $income)->where('created_at', '>=', $start)->where('created_at', '<', $start->addDay())->sum('amount_cents'),
            'total_income_cents' => (int) $income->sum('amount_cents'),
            'tagline' => $content->memberText('home.tagline', $language, ContentCatalog::DEFAULT_TAGLINE),
            'business_date' => $start->setTimezone(BusinessCalendar::TIMEZONE)->toDateString(),
        ]]);
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'direction' => ['nullable', Rule::in(['all', 'income', 'expense'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'include_entry' => ['nullable', 'integer', 'min:1'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', Rule::when($request->filled('from'), ['after_or_equal:from'])],
        ]);

        $query = WalletEntry::query()->where('user_id', $request->user()->id);
        if (isset($filters['from'])) {
            $query->where('created_at', '>=', BusinessCalendar::dayStart($filters['from']));
        }
        if (isset($filters['to'])) {
            $query->where('created_at', '<', BusinessCalendar::dayStart($filters['to'])->addDay());
        }
        $summary = (clone $query)->selectRaw(
            'SUM(CASE WHEN amount_cents > 0 THEN amount_cents ELSE 0 END) AS income_cents,
             SUM(CASE WHEN amount_cents < 0 THEN -amount_cents ELSE 0 END) AS expense_cents'
        )->toBase()->first();
        match ($filters['direction'] ?? 'all') {
            'income' => $query->where('amount_cents', '>', 0),
            'expense' => $query->where('amount_cents', '<', 0),
            default => null,
        };
        $page = (clone $query)->orderByDesc('created_at')->orderByDesc('id')->paginate($filters['per_page'] ?? 20);
        if ($page->currentPage() === 1 && isset($filters['include_entry']) && ! $page->getCollection()->contains('id', $filters['include_entry'])) {
            $entry = (clone $query)->find($filters['include_entry']);
            if ($entry) {
                $page->getCollection()->prepend($entry);
            }
        }
        $days = $page->getCollection()->map(fn (WalletEntry $entry) => $entry->created_at->copy()
            ->setTimezone(BusinessCalendar::TIMEZONE)->toDateString())->unique()->mapWithKeys(function (string $day) use ($query): array {
                $start = BusinessCalendar::dayStart($day);
                $totals = (clone $query)->where('created_at', '>=', $start)->where('created_at', '<', $start->addDay())
                    ->selectRaw('COUNT(*) AS entry_count, SUM(amount_cents) AS net_cents')->toBase()->first();

                return [$day => ['count' => (int) $totals->entry_count, 'net_cents' => (int) $totals->net_cents]];
            });
        $withdrawals = Withdrawal::query()
            ->whereIn('wallet_entry_id', $page->getCollection()->where('type', 'withdrawal')->pluck('id'))
            ->get()->keyBy('wallet_entry_id');

        return response()->json([
            'data' => $page->getCollection()->map(fn (WalletEntry $entry) => $this->entry($entry, $withdrawals->get($entry->id))),
            'meta' => [
                'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage(),
                'summary' => ['income_cents' => (int) $summary->income_cents, 'expense_cents' => (int) $summary->expense_cents],
                'days' => (object) $days->all(),
            ],
        ]);
    }

    public function show(Request $request, int $entry): JsonResponse
    {
        $entry = WalletEntry::query()->where('user_id', $request->user()->id)->findOrFail($entry);
        $withdrawal = $entry->type === 'withdrawal' ? Withdrawal::query()->where('wallet_entry_id', $entry->id)->first() : null;

        return response()->json(['data' => $this->entry($entry, $withdrawal)]);
    }

    private function entry(WalletEntry $entry, ?Withdrawal $withdrawal): array
    {
        return [
            'id' => $entry->id,
            'type' => $entry->type,
            'reference' => $entry->reference,
            'amount_cents' => $entry->amount_cents,
            'balance_after_cents' => $entry->balance_after_cents,
            'currency' => 'USD',
            'direction' => $entry->amount_cents > 0 ? 'income' : 'expense',
            'status' => $withdrawal?->publicStatus() ?? 'posted',
            'withdrawal_id' => $withdrawal?->id,
            'activity_kind' => $entry->metadata['activity_kind'] ?? null,
            'created_at' => $entry->created_at->toISOString(),
        ];
    }
}

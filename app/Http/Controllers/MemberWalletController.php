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
            'tagline' => $content->text('home.tagline', $language, ContentCatalog::DEFAULT_TAGLINE),
            'business_date' => $start->setTimezone(BusinessCalendar::TIMEZONE)->toDateString(),
        ]]);
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'direction' => ['nullable', Rule::in(['all', 'income', 'expense'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = WalletEntry::query()->where('user_id', $request->user()->id);
        match ($filters['direction'] ?? 'all') {
            'income' => $query->where('amount_cents', '>', 0),
            'expense' => $query->where('amount_cents', '<', 0),
            default => null,
        };
        $page = $query->orderByDesc('created_at')->orderByDesc('id')->paginate($filters['per_page'] ?? 20);
        $withdrawals = Withdrawal::query()
            ->whereIn('wallet_entry_id', $page->getCollection()->where('type', 'withdrawal')->pluck('id'))
            ->get()->keyBy('wallet_entry_id');

        return response()->json([
            'data' => $page->getCollection()->map(fn (WalletEntry $entry) => $this->entry($entry, $withdrawals->get($entry->id))),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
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

<?php

namespace App\Http\Controllers;

use App\Models\Deposit;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\BusinessCalendar;
use App\Services\ChainAddress;
use App\Services\DepositChecks;
use App\Services\Payments;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use RuntimeException;

class MemberPaymentsController extends Controller
{
    public function __construct(private Payments $payments) {}

    public function depositMethods(): JsonResponse
    {
        return response()->json(['data' => $this->payments->enabledMethods()
            ->orderBy('token')->orderBy('network')->get(['token', 'network', 'contract', 'confirmations'])]);
    }

    public function depositAddress(Request $request): JsonResponse
    {
        $input = $request->validate(['token' => ['required', 'in:USDT'], 'network' => ['required', 'in:TRC20,BEP20']]);

        try {
            $record = $this->payments->getDepositAddress($request->user()->id, $input['token'], $input['network']);
        } catch (ModelNotFoundException $exception) {
            throw $exception;
        } catch (RuntimeException $exception) {
            report($exception);

            return response()->json(['code' => 'deposit_address_unavailable', 'message' => '充值地址暂时无法获取，请重试。'], 503);
        }

        return response()->json(['data' => ['token' => $input['token'], 'network' => $record->network, 'address' => $record->address]]);
    }

    public function deposits(Request $request): JsonResponse
    {
        $input = $request->validate([
            'after' => ['sometimes', 'integer', 'min:0'],
            'token' => ['required_with:network', 'in:USDT,USDC'],
            'network' => ['required_with:token', 'in:TRC20,BEP20'],
        ]);
        $query = Deposit::query()->with('method')->where('user_id', $request->user()->id);
        $confirming = (clone $query)->where('status', 'confirming')
            ->when(isset($input['token']), fn ($query) => $query->whereRelation('method', 'token', $input['token'])->where('network', $input['network']))
            ->latest('id')->limit(25)->get();
        $credits = (clone $query)->where('status', 'credited');
        $head = $credits->max('wallet_entry_id') ?? 0;
        $cursor = (int) ($input['after'] ?? $head);
        $new = $credits->where('wallet_entry_id', '>', $cursor)->orderBy('wallet_entry_id')->limit(51)->get();
        $page = $new->take(50);

        return response()->json(['data' => [
            'confirming' => $confirming->map($this->depositPayload(...)),
            'credited' => $page->map($this->depositPayload(...)),
            'cursor' => $page->last()?->wallet_entry_id ?? $cursor,
            'has_more' => $new->count() > 50,
            'balance_cents' => $request->user()->fresh()->balance_cents,
        ]]);
    }

    public function startDepositCheck(Request $request, DepositChecks $checks): JsonResponse
    {
        $input = $request->validate(['token' => ['required', 'in:USDT'], 'network' => ['required', 'in:TRC20,BEP20']]);
        abort_unless($this->payments->depositChecksAvailable(), 503, '链上查询暂时不可用，请稍后重试。');

        return response()->json(['data' => $checks->start($request->user()->id, $input['token'], $input['network'])], 202);
    }

    public function depositCheck(Request $request, DepositChecks $checks): JsonResponse
    {
        $input = $request->validate(['token' => ['required', 'in:USDT,USDC'], 'network' => ['required', 'in:TRC20,BEP20']]);

        return response()->json(['data' => $checks->current($request->user()->id, $input['token'], $input['network'])]);
    }

    public function depositRecords(Request $request): JsonResponse
    {
        $filters = $this->recordFilters($request, ['confirming', 'credited', 'below_precision']);
        $query = $this->recordPeriod(Deposit::query()->where('user_id', $request->user()->id), $filters);
        $summary = (clone $query)->whereIn('status', ['credited', 'confirming'])
            ->selectRaw('status, SUM(amount_cents) AS amount_total')->groupBy('status')->toBase()->pluck('amount_total', 'status');
        $records = $query->with('method')->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->latest('created_at')->latest('id')->paginate(20);

        return response()->json([
            'data' => $records->getCollection()->map(fn (Deposit $record) => $this->depositPayload($record) + [
                'transfer_amount' => (string) $record->amount,
            ]),
            'meta' => [
                'page' => $records->currentPage(), 'last_page' => $records->lastPage(), 'total' => $records->total(),
                'credited_cents' => (int) ($summary['credited'] ?? 0), 'confirming_cents' => (int) ($summary['confirming'] ?? 0),
            ],
        ]);
    }

    public function payoutAddress(Request $request): JsonResponse
    {
        return response()->json(['data' => ['network' => $request->user()->payout_network, 'token' => $request->user()->payout_token, 'address' => $request->user()->payout_address]]);
    }

    public function savePayoutAddress(Request $request): JsonResponse
    {
        $network = $request->user()->payout_network;
        $input = $request->validate(['address' => ['required', ChainAddress::rule($network)]]);
        $address = ChainAddress::normalize($network, $input['address']);
        User::query()->whereKey($request->user()->id)->update(['payout_address' => $address]);

        return response()->json(['data' => ['network' => $network, 'token' => $request->user()->payout_token, 'address' => $address]]);
    }

    public function withdrawalSettings(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->payments->quote($request->user())]);
    }

    public function withdrawalQuote(Request $request): JsonResponse
    {
        $input = $request->validate(['amount_cents' => $this->amountRules(1)]);

        return response()->json(['data' => $this->payments->quote($request->user(), (int) $input['amount_cents'])]);
    }

    public function submitWithdrawal(Request $request): JsonResponse
    {
        $input = $request->validate([
            'amount_cents' => $this->amountRules(1),
            'confirmed_address' => ['required', 'string', 'max:64'],
            'token' => ['required', 'in:USDT,USDC'],
            'network' => ['required', 'in:BEP20,TRC20'],
            'payment_password' => ['required', 'digits:6'],
            'confirmed_fee_cents' => $this->amountRules(0),
        ]);
        $key = Validator::make(
            ['idempotency_key' => $request->header('Idempotency-Key')],
            ['idempotency_key' => ['required', 'string', 'regex:/\A[A-Za-z0-9_.:-]{1,64}\z/']],
        )->validate()['idempotency_key'];
        $result = $this->payments->requestWithdrawal(
            $request->user()->id,
            (int) $input['amount_cents'],
            $input['confirmed_address'],
            (int) $input['confirmed_fee_cents'],
            $key,
            (string) $input['payment_password'],
            $input['token'],
            $input['network'],
        );
        if (isset($result['quote'])) {
            return response()->json([
                'code' => 'withdrawal_quote_changed',
                'message' => '提现信息已更新，请重新确认',
                'data' => $result['quote'],
            ], 409);
        }

        return response()->json(['data' => $this->withdrawalPayload($result['withdrawal']) + ['balance_cents' => $result['balance_cents']]], $result['created'] ? 201 : 200);
    }

    public function showWithdrawal(Request $request, int $withdrawal): JsonResponse
    {
        $record = Withdrawal::query()->where('user_id', $request->user()->id)->findOrFail($withdrawal);

        return response()->json(['data' => $this->withdrawalPayload($record)]);
    }

    public function withdrawalRecords(Request $request): JsonResponse
    {
        $filters = $this->recordFilters($request, ['processing', 'completed', 'failed']);
        $query = $this->recordPeriod(Withdrawal::query()->where('user_id', $request->user()->id), $filters);
        $terminal = ['completed', 'failed'];
        $completed = (clone $query)->where('status', 'completed')->sum('amount_cents');
        $processing = (clone $query)->whereNotIn('status', $terminal)->sum('amount_cents');
        $status = $filters['status'] ?? null;
        match ($status) {
            'processing' => $query->whereNotIn('status', $terminal),
            'completed', 'failed' => $query->where('status', $status),
            default => null,
        };
        $records = $query->latest('created_at')->latest('id')->paginate(20);

        return response()->json([
            'data' => $records->getCollection()->map($this->withdrawalPayload(...)),
            'meta' => [
                'page' => $records->currentPage(), 'last_page' => $records->lastPage(), 'total' => $records->total(),
                'completed_cents' => (int) $completed, 'processing_cents' => (int) $processing,
            ],
        ]);
    }

    private function recordFilters(Request $request, array $statuses): array
    {
        return $request->validate([
            'order_no' => ['sometimes', 'nullable', 'string', 'max:16'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', Rule::in($statuses)],
            'date_from' => ['required_with:date_to', 'date_format:Y-m-d'],
            'date_to' => ['required_with:date_from', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ]);
    }

    private function recordPeriod(Builder $query, array $filters): Builder
    {
        if (isset($filters['date_from'], $filters['date_to'])) {
            $query->where('created_at', '>=', BusinessCalendar::dayStart($filters['date_from']))
                ->where('created_at', '<', BusinessCalendar::dayStart($filters['date_to'])->addDay());
        }

        return $query->when($filters['order_no'] ?? null, fn (Builder $query, string $number) => $query->where('order_no', $number));
    }

    private function depositPayload(Deposit $deposit): array
    {
        return [
            'id' => $deposit->id,
            'order_no' => $deposit->order_no,
            'status' => $deposit->status,
            'token' => $deposit->method->token,
            'network' => $deposit->network,
            'confirmations' => $deposit->confirmations,
            'required_confirmations' => $deposit->required_confirmations,
            'amount_cents' => $deposit->status === 'credited' ? $deposit->amount_cents : null,
            'wallet_entry_id' => $deposit->wallet_entry_id,
            'detected_at' => $deposit->created_at?->toISOString(),
            'credited_at' => $deposit->credited_at?->toISOString(),
        ];
    }

    private function withdrawalPayload(Withdrawal $withdrawal): array
    {
        return [
            'id' => $withdrawal->id,
            'order_no' => $withdrawal->order_no,
            'wallet_entry_id' => $withdrawal->wallet_entry_id,
            'refund_wallet_entry_id' => $withdrawal->refund_wallet_entry_id,
            'status' => $withdrawal->publicStatus(),
            'token' => $withdrawal->token,
            'network' => $withdrawal->network,
            'address' => $withdrawal->address,
            'failure_reason' => $withdrawal->failure_reason,
            'amount_cents' => $withdrawal->amount_cents,
            'fee_cents' => $withdrawal->fee_cents,
            'total_debit_cents' => $withdrawal->total_debit_cents,
            'received_amount_cents' => $withdrawal->amount_cents,
            'transaction_hash' => $withdrawal->transaction_hash,
            'created_at' => $withdrawal->created_at?->toISOString(),
        ];
    }

    private function amountRules(int $minimum): array
    {
        return ['required', 'integer', "min:{$minimum}", 'max:'.Payments::MAX_AMOUNT_CENTS];
    }
}

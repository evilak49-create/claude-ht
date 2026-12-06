<?php

namespace App\Http\Controllers;

use App\Services\ChainAddress;
use App\Services\PaymentDispatch;
use App\Services\Payments;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use JsonException;
use Symfony\Component\HttpFoundation\Response;

class PaymentsCallbackController extends Controller
{
    public function __invoke(Request $request, Payments $payments, PaymentDispatch $dispatch): Response
    {
        $secret = config('payments.webhook_secret');
        $timestamp = $request->header('X-Payment-Timestamp', '');
        $signature = $request->header('X-Payment-Signature', '');
        abort_unless(
            is_string($secret) && strlen($secret) >= 32
                && preg_match('/\A[0-9]{1,11}\z/', $timestamp)
                && abs(now()->timestamp - (int) $timestamp) <= 300
                && hash_equals(hash_hmac('sha256', $timestamp.'.'.$request->getContent(), $secret), $signature),
            401,
            '支付回调签名无效。',
        );

        abort_unless($request->isJson(), 415, '支付回调须使用 JSON。');
        try {
            $body = json_decode($request->getContent(), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            abort(400, '支付回调 JSON 格式无效。');
        }
        abort_unless(is_array($body), 400, '支付回调 JSON 格式无效。');

        $type = Validator::make($body, ['type' => ['required', 'in:deposit,payout,sweep']])->validate()['type'];
        match ($type) {
            'deposit' => $payments->receiveDeposit($this->deposit($body)),
            'payout' => $payments->receivePayout($this->payout($body)),
            'sweep' => $dispatch->receiveSweep($this->sweep($body)),
        };

        return response()->noContent();
    }

    private function deposit(array $body): array
    {
        $network = Validator::make($body, ['network' => ['required', 'in:TRC20,BEP20']])->validate()['network'];
        $data = Validator::make($body, [
            'token' => ['required', 'in:USDT,USDC'],
            'address' => ['required', ChainAddress::rule($network)],
            'contract' => ['required', ChainAddress::rule($network)],
            'transaction_hash' => $this->hashRules(),
            'transfer_index' => ['required', 'integer', 'between:0,2147483647'],
            'amount' => ['required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,18})?\z/'],
            'confirmations' => ['required', 'integer', 'between:0,2147483647'],
        ])->validate();
        $data['transaction_hash'] = $this->normalizeHash($data['transaction_hash']);
        $data['confirmations'] = (int) $data['confirmations'];

        return $data + ['network' => $network];
    }

    private function payout(array $body): array
    {
        $reference = Validator::make($body, ['reference' => ['required', 'regex:/\Awithdrawal:[1-9][0-9]{0,17}\z/']])->validate()['reference'];
        $order = \App\Models\Withdrawal::query()->findOrFail((int) substr($reference, strlen('withdrawal:')));
        $data = Validator::make($body, [
            'reference' => ['required', 'regex:/\Awithdrawal:[1-9][0-9]{0,17}\z/'],
            'status' => ['required', 'in:completed,failed'],
            'address' => ['required', ChainAddress::rule($order->network)],
            'network' => ['sometimes', 'in:'.$order->network],
            'token' => ['sometimes', 'in:'.$order->token],
            'amount_cents' => ['required', 'integer', 'between:1,'.Payments::MAX_AMOUNT_CENTS],
            'failure_reason' => ['nullable', 'string', 'max:255'],
            'transaction_hash' => ['required_if:status,completed', 'nullable', ...$this->hashRules(false)],
        ])->validate();
        $data['amount_cents'] = (int) $data['amount_cents'];
        $data['transaction_hash'] = $this->normalizeHash($data['transaction_hash'] ?? null);

        return $data;
    }

    private function sweep(array $body): array
    {
        $network = Validator::make($body, ['network' => ['required', 'in:TRC20,BEP20']])->validate()['network'];
        $data = Validator::make($body, [
            'reference' => ['required', 'regex:/\Asweep:[1-9][0-9]{0,17}:[1-9][0-9]{0,8}\z/'],
            'status' => ['required', 'in:completed,failed,empty'],
            'address' => ['required', ChainAddress::rule($network)],
            'transaction_hash' => ['required_if:status,completed', 'nullable', ...$this->hashRules(false)],
            'actual_amount' => ['required_if:status,empty', 'nullable', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,77})(?:\.[0-9]{1,18})?\z/'],
        ])->validate();
        $data['transaction_hash'] = $this->normalizeHash($data['transaction_hash'] ?? null);

        return $data + ['network' => $network];
    }

    private function hashRules(bool $required = true): array
    {
        return [...($required ? ['required'] : []), 'string', 'regex:/\A(?:0x)?[0-9a-f]{64}\z/i'];
    }

    private function normalizeHash(?string $hash): ?string
    {
        if ($hash === null) {
            return null;
        }
        $hash = strtolower($hash);

        return str_starts_with($hash, '0x') ? substr($hash, 2) : $hash;
    }
}

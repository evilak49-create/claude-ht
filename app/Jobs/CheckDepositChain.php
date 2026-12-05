<?php

namespace App\Jobs;

use App\Models\DepositCheck;
use App\Services\Payments;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class CheckDepositChain implements ShouldQueue
{
    use Queueable;

    public $timeout = 20;
    public $backoff = [8, 15, 30];

    public function __construct(public int $checkId, public int $expiresAt) {}

    public function retryUntil(): DateTimeInterface
    {
        return now()->setTimestamp($this->expiresAt);
    }

    public function handle(Payments $payments): void
    {
        $check = DepositCheck::query()->with(['depositAddress', 'method'])->find($this->checkId);
        if (! $check || $check->expires_at->isPast()) {
            return;
        }

        $payments->checkDeposit("deposit-check:{$check->id}", $check->depositAddress, $check->method, [
            'expires_at' => $check->expires_at->toIso8601String(),
        ]);
    }
}

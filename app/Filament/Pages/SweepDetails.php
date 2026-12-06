<?php

namespace App\Filament\Pages;

use App\Models\Deposit;
use App\Models\DepositMethod;
use App\Services\ManualSweep;
use App\Services\PaymentCustody;
use App\Services\PaymentDispatch;
use Filament\Pages\Page;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use RuntimeException;

class SweepDetails extends Page
{
    protected static ?string $title = '归集详情';
    protected static ?string $slug = 'sweep-funds/details/{network}/{token}';
    protected static bool $shouldRegisterNavigation = false;
    protected string $view = 'filament.pages.sweep-details';

    #[Locked]
    public string $network;
    #[Locked]
    public string $token;
    #[Locked]
    public array $preview = [];
    #[Locked]
    public ?int $feeAccountId = null;
    #[Locked]
    public ?string $feeAddress = null;
    #[Locked]
    public ?int $batchId = null;
    #[Locked]
    public ?string $feedback = null;

    public static function canAccess(): bool
    {
        return SweepFunds::canAccess();
    }

    public function mount(string $network, string $token): void
    {
        $this->network = $network;
        $this->token = $token;
        $sweep = app(ManualSweep::class);
        if ($id = request()->integer('batch')) {
            $batch = DB::table('sweep_batches')->where(['id' => $id, 'network' => $network, 'token' => $token])->first();
            abort_unless($batch, 404);
            $rows = $this->batchDeposits($id);
            $this->batchId = $id;
            $this->preview = ['destination' => $batch->destination, 'amount' => $sweep->total($rows),
                'source_addresses' => $rows->pluck('depositAddress.address')->filter()->unique()->values()->all()];
            $this->feeAccountId = $batch->fee_account_id;
            $this->feeAddress = $batch->fee_address;

            return;
        }

        abort_unless(DepositMethod::query()->where(['network' => $network, 'token' => $token])->exists(), 404);
        $this->preview = $sweep->snapshot($network, $token);
        $account = $sweep->feeAccount($network, $token);
        $this->feeAccountId = $account?->id;
        $this->feeAddress = $account?->address;
    }

    public function confirm(#[\SensitiveParameter] string $keySuffix): void
    {
        abort_unless(static::canAccess(), 403);
        $this->feedback = null;
        if ($keySuffix === '' || ! $this->feeAccountId || ! $this->feeAddress) {
            $this->feedback = $keySuffix === '' ? '请输入密钥后半段。' : '请先配置本网络的默认付款账户。';

            return;
        }
        $sweep = app(ManualSweep::class);
        try {
            $this->batchId ??= $sweep->reserveFunded(auth('admin')->user(), $this->network, $this->token,
                $this->preview['fingerprint'], $this->feeAccountId, $this->feeAddress);
            $sweep->authorizeFunded(auth('admin')->user(), $this->batchId, $keySuffix);
        } catch (ValidationException $exception) {
            $this->feedback = $exception->errors()['keySuffix'][0] ?? '归集未授权，请重试。';
        } catch (RuntimeException) {
            $this->feedback = '签名服务暂不可用。可使用当前批次重试授权。';
        }
    }

    public function retryAddress(int $id, PaymentDispatch $dispatch): void
    {
        abort_unless(static::canAccess() && $this->batchId, 403);
        $leader = Deposit::query()->whereKey($id)->where('sweep_batch_id', $this->batchId)->where('sweep_status', 'failed')
            ->whereColumn('sweep_leader_id', 'id')->firstOrFail();
        $dispatch->retrySweep($leader->id);
    }

    protected function getViewData(): array
    {
        $batch = $this->batchId ? DB::table('sweep_batches')->find($this->batchId) : null;
        $rows = $batch ? $this->batchDeposits($batch->id) : collect();
        $sweep = app(ManualSweep::class);
        $groups = $rows->groupBy(fn (Deposit $deposit) => $deposit->sweep_leader_id ?? $deposit->id)
            ->map(fn ($rows): array => ['leader' => $rows->first(), 'count' => $rows->count(), 'amount' => $sweep->total($rows)]);
        $unavailable = false;
        $progress = collect();
        if ($batch?->fee_authorized_at) {
            try {
                $progress = collect(app(PaymentCustody::class)->sweepProgress($batch->id, $this->network))->keyBy('reference');
            } catch (RuntimeException) {
                $unavailable = true;
            }
        }

        return [
            'batch' => $batch, 'progress' => $progress, 'rows' => $rows, 'groups' => $groups, 'unavailable' => $unavailable,
            'summaryAmount' => $batch ? $sweep->total($rows) : $this->preview['amount'],
            'canConfirm' => $this->feeAccountId && $this->feeAddress && $this->preview['destination'] && $this->preview['source_addresses']
                && (! $batch || ($batch->administrator_id === auth('admin')->id()
                    && (! $batch->fee_authorized_at || $progress->contains('stage', 'authorization_expired')))),
        ];
    }

    private function batchDeposits(int $batch): \Illuminate\Database\Eloquent\Collection
    {
        return Deposit::query()->where('sweep_batch_id', $batch)->with('depositAddress:id,address')->orderBy('id')->get();
    }
}

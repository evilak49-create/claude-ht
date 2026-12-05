<?php

namespace App\Filament\Pages;

use App\Models\Deposit;
use App\Models\DepositMethod;
use App\Services\ManualSweep;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\DB;

class SweepFunds extends Page
{
    protected static ?string $title = '资金归集';
    protected static string|\UnitEnum|null $navigationGroup = '资金管理';
    protected string $view = 'filament.pages.sweep-funds';

    public ?string $network = null;
    public ?string $token = null;
    public ?array $preview = null;
    public string $totp = '';

    public static function canAccess(): bool
    {
        return auth('admin')->user()?->allows('funds.sweep') ?? false;
    }

    public function prepare(string $network, string $token): void
    {
        abort_unless(static::canAccess(), 403);
        abort_unless(DepositMethod::query()->where('network', $network)->where('token', $token)->exists(), 404);
        $this->network = $network;
        $this->token = $token;
        $this->preview = app(ManualSweep::class)->snapshot($network, $token);
        $this->totp = '';
    }

    public function queue(ManualSweep $sweep): void
    {
        abort_unless(static::canAccess() && is_array($this->preview) && $this->network && $this->token, 403);
        $this->validate(['totp' => 'required|regex:/^[0-9]{6}$/D']);
        $id = $sweep->submit(auth('admin')->user(), $this->network, $this->token, $this->preview['fingerprint'], $this->totp);
        $this->reset('preview', 'totp');
        Notification::make()->title("归集批次 #{$id} 已排队")->success()->send();
    }

    protected function getViewData(): array
    {
        $sweep = app(ManualSweep::class);
        $methods = DepositMethod::query()->orderBy('token')->orderBy('network')->get();
        $overview = $methods->map(function (DepositMethod $method) use ($sweep): array {
            $records = Deposit::query()->where('deposit_method_id', $method->id)->where('status', 'credited')->get();
            return [
                'network' => $method->network, 'token' => $method->token, 'received' => $sweep->total($records),
                'queued' => $sweep->total($records->where('sweep_status', 'queued')),
                'sending' => $sweep->total($records->where('sweep_status', 'sending')),
                'completed' => $sweep->total($records->where('sweep_status', 'completed')),
                'failed' => $records->where('sweep_status', 'failed')->count(),
            ];
        });

        return ['overview' => $overview, 'batches' => DB::table('sweep_batches')->latest('id')->limit(30)->get()];
    }
}

<?php

namespace App\Filament\Pages;

use App\Filament\AdminDateFilter;
use App\Filament\Resources\Payments\PaymentNetworkResource;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use App\Models\Deposit;
use App\Models\DepositMethod;
use App\Models\PaymentNetwork;
use App\Services\ChainAddress;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use App\Services\ManualSweep;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Livewire\WithPagination;

class SweepFunds extends Page
{
    use WithPagination;

    protected static ?string $title = '资金归集';
    protected static string|\UnitEnum|null $navigationGroup = '资金管理';
    protected static ?int $navigationSort = 40;
    protected string $view = 'filament.pages.sweep-funds';

    public ?string $network = null;
    public ?string $token = null;
    public ?array $preview = null;
    public ?string $batchFrom = null;
    public ?string $batchUntil = null;
    #[Locked]
    public array $batchDates = [];
    public string $totp = '';

    public static function canAccess(): bool
    {
        return auth('admin')->user()?->allows('funds.sweep') ?? false;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('configureSweep')->label('归集配置')->icon(Heroicon::Cog6Tooth)
                ->authorize(fn (): bool => PaymentNetworkResource::canAccess())
                ->modalHeading('归集配置')
                ->modalSubmitActionLabel('保存')
                ->schema([
                    Select::make('network')->label('网络')->options(['TRC20' => 'TRC20', 'BEP20' => 'BEP20'])
                        ->required()->live()->in(['TRC20', 'BEP20'])
                        ->afterStateUpdated(fn (?string $state, Set $set) => $set('address', PaymentNetwork::query()->whereKey($state)->value('sweep_address'))),
                    TextInput::make('address')->label('平台归集地址')->required()->maxLength(64)
                        ->rule(fn (Get $get) => ChainAddress::rule((string) $get('network'))),
                ])
                ->action(function (array $data, Action $action): void {
                    PaymentNetwork::query()->findOrFail($data['network'])->update([
                        'sweep_address' => ChainAddress::normalize($data['network'], $data['address']),
                    ]);

                    $action->success();
                })->successNotificationTitle('归集配置已保存'),
        ];
    }

    public function prepare(string $network, string $token): void
    {
        abort_unless(static::canAccess(), 403);
        abort_unless(DepositMethod::query()->where('network', $network)->where('token', $token)->exists(), 404);
        $this->network = $network;
        $this->token = $token;
        $this->preview = app(ManualSweep::class)->snapshot($network, $token);
        $this->totp = '';
        $this->resetValidation('totp');
    }

    public function cancelPreview(): void
    {
        $this->reset('network', 'token', 'preview', 'totp');
        $this->resetValidation('totp');
    }

    public function queue(ManualSweep $sweep): void
    {
        abort_unless(static::canAccess() && is_array($this->preview) && $this->network && $this->token, 403);
        $this->validate(['totp' => 'required|regex:/^[0-9]{6}$/D']);
        $id = $sweep->submit(auth('admin')->user(), $this->network, $this->token, $this->preview['fingerprint'], $this->totp);
        $this->cancelPreview();
        Notification::make()->title("归集批次 #{$id} 已排队")->success()->send();
    }

    public function filterBatches(): void
    {
        $dates = $this->validate([
            'batchFrom' => ['nullable', 'date_format:Y-m-d'],
            'batchUntil' => ['nullable', 'date_format:Y-m-d', ...($this->batchFrom ? ['after_or_equal:batchFrom'] : [])],
        ], attributes: ['batchFrom' => '开始日期', 'batchUntil' => '结束日期']);

        $this->batchDates = ['from' => $dates['batchFrom'], 'until' => $dates['batchUntil']];
        $this->resetPage('batches');
    }

    public function resetBatchFilters(): void
    {
        $this->reset('batchFrom', 'batchUntil', 'batchDates');
        $this->resetValidation(['batchFrom', 'batchUntil']);
        $this->resetPage('batches');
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
                'waiting_fee' => $sweep->total($records->where('sweep_status', 'waiting_fee')),
                'completed' => $sweep->total($records->where('sweep_status', 'completed')),
                'failed' => $records->where('sweep_status', 'failed')->count(),
            ];
        });

        $batches = AdminDateFilter::apply(DB::table('sweep_batches'), 'created_at', $this->batchDates)
            ->latest('created_at')->latest('id')->paginate(30, pageName: 'batches');

        return ['overview' => $overview, 'batches' => $batches];
    }
}

<?php

namespace App\Filament\Resources\Payments;

use App\Filament\AdminResource;
use App\Filament\Resources\MemberResource;
use App\Filament\AdminStatus;
use App\Filament\Resources\Payments\Pages\ManageDepositAddresses;
use App\Models\DepositAddress;
use App\Services\ManualSweep;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class DepositAddressResource extends AdminResource
{
    protected static ?string $model = DepositAddress::class;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $modelLabel = '会员充值地址';

    public static function table(Table $table): Table
    {
        return $table->modifyQueryUsing(fn (Builder $query) => $query->with([
            'deposits' => fn ($deposits) => $deposits->select(['id', 'deposit_address_id', 'deposit_method_id', 'amount', 'sweep_status'])
                ->whereIn('status', ['credited', 'below_precision'])->with('method:id,token'),
        ]))->columns([
            TextColumn::make('user.name')->label('会员')->searchable()
                ->url(fn (DepositAddress $record): ?string => MemberResource::detailUrl($record->user)),
            TextColumn::make('user_id')->label('会员编号')->searchable()
                ->url(fn (DepositAddress $record): ?string => MemberResource::detailUrl($record->user)),
            TextColumn::make('network')->label('网络'),
            TextColumn::make('address')->label('充值地址')->searchable()->copyable(),
            TextColumn::make('address_balance')->label('地址余额')->placeholder('—')->listWithLineBreaks()->weight('semibold')
                ->tooltip('按后台记录计算，已确认收款减去已完成归集的金额。')
                ->state(fn (DepositAddress $record): array => self::amountsByToken($record, remaining: true)),
            TextColumn::make('total_received')->label('累计收款')->placeholder('—')->listWithLineBreaks()
                ->state(fn (DepositAddress $record): array => self::amountsByToken($record)),
            TextColumn::make('custody_status')->label('自有签名状态')->badge()
                ->state(fn (DepositAddress $record): string => $record->custody_key_reference ? '已核对' : '待核对')
                ->color(AdminStatus::color(...)),
            TextColumn::make('created_at')->label('分配时间')->dateTime(),
        ])->filters([SelectFilter::make('network')->label('网络')->options(['TRC20' => 'TRC20', 'BEP20' => 'BEP20'])]);
    }

    private static function amountsByToken(DepositAddress $record, bool $remaining = false): array
    {
        $sweep = app(ManualSweep::class);

        return $record->deposits->groupBy('method.token')->sortKeys()
            ->map(function (Collection $deposits, string $token) use ($sweep, $remaining): string {
                $records = $remaining ? $deposits->where('sweep_status', '!=', 'completed') : $deposits;

                return $sweep->total($records).' '.$token;
            })->values()->all();
    }

    public static function getPages(): array
    {
        return ['index' => ManageDepositAddresses::route('/')];
    }
}

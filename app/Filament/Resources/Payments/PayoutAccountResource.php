<?php

namespace App\Filament\Resources\Payments;

use App\Filament\AdminResource;
use App\Filament\Resources\Payments\Pages\ManagePayoutAccounts;
use App\Models\PayoutAccount;
use App\Models\Withdrawal;
use App\Services\ChainAddress;
use App\Services\PaymentCustody;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PayoutAccountResource extends AdminResource
{
    protected static ?string $model = PayoutAccount::class;
    protected static bool $shouldRegisterNavigation = false;
    protected static ?string $pluralModelLabel = '付款账户';

    public static function canAccess(): bool
    {
        return auth('admin')->user()?->allows('funds.configure') ?? false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('token')->label('币种')->options(['USDT' => 'USDT'])->default('USDT')->required()->disabledOn('edit'),
            Select::make('network')->label('网络')->options(['BEP20' => 'BEP20', 'TRC20' => 'TRC20'])->required()->disabledOn('edit'),
            TextInput::make('address')->label('出款地址')->required()->maxLength(64)->disabledOn('edit'),
            TextInput::make('key_prefix')->label('密钥')->password()
                ->required(fn (?PayoutAccount $record) => ! $record)
                ->helperText(fn (?PayoutAccount $record) => $record?->uses_split_key ? '留空保留原密钥。' : null)
                ->formatStateUsing(fn () => null)->dehydrated(fn ($state) => filled($state)),
            Toggle::make('enabled')->label('启用')->default(true),
            Toggle::make('is_default')->label('设为默认'),
        ]);
    }

    public static function save(#[\SensitiveParameter] array $data, ?PayoutAccount $record = null): PayoutAccount
    {
        abort_unless(static::canAccess(), 403);
        $network = $record?->network ?? $data['network'];
        $token = $record?->token ?? $data['token'];
        $address = ChainAddress::normalize($network, $record?->address ?? $data['address']);
        if (! $address) {
            throw ValidationException::withMessages(['mountedActions.0.data.address' => '地址与网络不匹配。']);
        }
        $prefix = $data['key_prefix'] ?? null;
        unset($data['key_prefix']);
        if (! $record || $prefix !== null) {
            if ($token !== 'USDT' || ! is_string($prefix) || $prefix === '') {
                throw ValidationException::withMessages(['mountedActions.0.data.key_prefix' => '请核对币种和密钥。']);
            }
            try {
                $data['signing_account'] = app(PaymentCustody::class)->enrollPayoutKey(
                    $network, $address, $prefix, replace: (bool) $record?->uses_split_key,
                );
            } catch (\RuntimeException) {
                throw ValidationException::withMessages(['mountedActions.0.data.key_prefix' => '签名服务未确认保存。请检查配置，或使用相同密钥前半段重试。']);
            }
            $data['uses_split_key'] = true;
        }

        return DB::transaction(function () use ($data, $record, $address): PayoutAccount {
            $account = $record ? PayoutAccount::query()->lockForUpdate()->findOrFail($record->id) : new PayoutAccount;
            $account->fill($data);
            $account->address = $address;
            $account->is_default = $account->enabled && $account->is_default;
            if ($account->is_default) {
                PayoutAccount::query()->where('network', $account->network)->where('token', $account->token)
                    ->when($account->exists, fn ($query) => $query->whereKeyNot($account->id))->update(['is_default' => false]);
            }
            $account->save();
            return $account;
        }, 3);
    }

    public static function table(Table $table): Table
    {
        return $table->modifyQueryUsing(fn (Builder $query): Builder => $query->withExists(['withdrawals', 'fundedSweeps']))->columns([
            TextColumn::make('id')->label('ID'),
            TextColumn::make('token')->label('币种'),
            TextColumn::make('network')->label('网络'),
            TextColumn::make('address')->label('地址')->searchable()->copyable(),
            TextColumn::make('available_cents')->label('已核对可用余额')->placeholder('未同步')->formatStateUsing(fn ($state) => number_format($state / 100, 2)),
            TextColumn::make('sent')->label('累计成功出款')->state(fn (PayoutAccount $record) => Withdrawal::query()->where('payout_account_id', $record->id)->where('status', 'completed')->sum('amount_cents') / 100),
            IconColumn::make('is_default')->label('默认')->boolean(),
            IconColumn::make('enabled')->label('启用')->boolean(),
        ])->filters([
            SelectFilter::make('token')->label('币种')->options(['USDT' => 'USDT', 'USDC' => 'USDC']),
            SelectFilter::make('network')->label('网络')->options(['BEP20' => 'BEP20', 'TRC20' => 'TRC20']),
        ])->recordActions([
            EditAction::make()->using(fn (PayoutAccount $record, array $data) => static::save($data, $record)),
            DeleteAction::make()->label('删除')->modalHeading('删除付款账户')->modalSubmitActionLabel('删除')
                ->modalDescription(fn (PayoutAccount $record): string => "{$record->token} · {$record->network} · {$record->address}")
                ->visible(fn (PayoutAccount $record): bool => ! $record->withdrawals_exists && ! $record->funded_sweeps_exists)
                ->successNotificationTitle('付款账户已删除')
                ->failureNotificationTitle('无法删除付款账户')
                ->failureNotificationBody('此付款账户已有出款或归集记录，请通过编辑停用。')
                ->using(fn (PayoutAccount $record): bool => PayoutAccount::query()->whereKey($record->id)
                    ->whereDoesntHave('withdrawals')->whereDoesntHave('fundedSweeps')->delete() === 1),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManagePayoutAccounts::route('/')];
    }
}

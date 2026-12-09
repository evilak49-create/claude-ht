<?php

namespace App\Filament\Resources;

use App\Filament\AdminResource;
use App\Filament\Resources\RentalAccountResource\Pages\ListRentalAccounts;
use App\Models\RentalAccount;
use App\Services\RentalMailbox;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Contracts\View\View;
use Throwable;

class RentalAccountResource extends AdminResource
{
    protected static ?string $model = RentalAccount::class;

    protected static ?string $pluralModelLabel = '账号管理';

    protected static string|\UnitEnum|null $navigationGroup = '出租管理';

    protected static ?int $navigationSort = 30;

    public static function table(Table $table): Table
    {
        return $table->modifyQueryUsing(fn (Builder $query) => $query->with('application'))
            ->columns([
                TextColumn::make('id')->label('ID')->sortable(),
                TextColumn::make('application.project_name')->label('提交类型')->searchable(),
                TextColumn::make('provider')->label('邮箱类型')->formatStateUsing(fn ($state) => RentalAccount::PROVIDERS[$state]),
                TextColumn::make('email')->label('账号信息')->searchable()->copyable(),
                TextColumn::make('subscription_ends_on')->label('到期时间')->date('Y-m-d')->placeholder('未记录')->sortable(),
                TextColumn::make('status')->label('状态')->badge()->formatStateUsing(fn ($state) => RentalAccount::STATUSES[$state]),
            ])->filters([SelectFilter::make('status')->label('状态')->options(RentalAccount::STATUSES)])
            ->recordActions([
                ActionGroup::make([
                    Action::make('invitation')->label('提取链接')->modalHeading('登录链接')->modalSubmitAction(false)
                        ->authorize('update')->visible(fn (RentalAccount $record) => $record->status !== 'expired')
                        ->modalContent(fn (RentalAccount $record) => view('filament.rental-invitation', [
                            'email' => $record->email, 'url' => self::invitation($record),
                        ])),
                    Action::make('rent')->label('标记已出租')->authorize('update')->requiresConfirmation()
                        ->visible(fn (RentalAccount $record) => $record->status === 'idle')
                        ->action(fn (RentalAccount $record) => $record->markRented()),
                    Action::make('expire')->label('标记为过期')->authorize('update')->requiresConfirmation()->color('danger')
                        ->visible(fn (RentalAccount $record) => in_array($record->status, ['idle', 'rented'], true))
                        ->action(fn (RentalAccount $record) => $record->markExpired()),
                    Action::make('latestMail')->label('最新邮件')->modalHeading('最新邮件')->modalWidth('4xl')
                        ->authorize('update')->modalSubmitAction(false)->modalCancelActionLabel('关闭')
                        ->modalContent(self::latestMail(...)),
                ])->label('操作')->button()->color('gray'),
            ]);
    }

    private static function latestMail(RentalAccount $record): View
    {
        try {
            $message = app(RentalMailbox::class)->latest($record->application);
        } catch (Throwable) {
            return view('filament.rental-latest-mail', ['failed' => true, 'message' => null]);
        }

        return view('filament.rental-latest-mail', ['failed' => false, 'message' => $message]);
    }

    private static function invitation(RentalAccount $record): ?string
    {
        if ($record->status === 'expired') {
            return null;
        }
        try {
            return app(RentalMailbox::class)->invitation($record->application);
        } catch (Throwable) {
            return null;
        }
    }

    public static function getPages(): array
    {
        return ['index' => ListRentalAccounts::route('/')];
    }
}

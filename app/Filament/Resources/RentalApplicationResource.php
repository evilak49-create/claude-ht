<?php

namespace App\Filament\Resources;

use App\Filament\AdminResource;
use App\Filament\AdminStatus;
use App\Filament\Resources\RentalApplicationResource\Pages\ListRentalApplications;
use App\Filament\Resources\RentalApplicationResource\Pages\RejectRentalApplication;
use App\Filament\Resources\RentalApplicationResource\Pages\ViewRentalMail;
use App\Filament\Resources\RentalApplicationResource\Pages\ViewRentalPayoutProgress;
use App\Models\Administrator;
use App\Models\RentalApplication;
use App\Services\BusinessRule;
use App\Services\IpCountry;
use App\Services\RentalWorkflow;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

class RentalApplicationResource extends AdminResource
{
    protected static ?string $model = RentalApplication::class;

    protected static ?string $modelLabel = '出租审核';

    protected static ?string $pluralModelLabel = '出租申请';

    protected static string|\UnitEnum|null $navigationGroup = '出租管理';

    protected static ?int $navigationSort = 20;

    protected static string $recordDateFilter = 'submit_date';

    protected static string $recordDateLabel = '提交日期';

    public static function table(Table $table): Table
    {
        return $table->modifyQueryUsing(fn (Builder $query) => $query->with(['user', 'shopItem']))->columns([
            TextColumn::make('order_no')->label('订单编号')->searchable()->copyable(),
            TextColumn::make('user.phone')->label('会员账号')->searchable(['phone', 'name'])
                ->state(fn (RentalApplication $record): ?string => $record->user?->phone ?: $record->user?->name)
                ->url(fn (RentalApplication $record): ?string => MemberResource::detailUrl($record->user)),
            TextColumn::make('project_name')->label('项目')->searchable(),
            TextColumn::make('contacts')->label('联系方式')->state(self::contacts(...)),
            TextColumn::make('source')->label('来源')->state(fn (RentalApplication $record): string => $record->shopItem ? '商城托管' : '自带账号'),
            TextColumn::make('status')->label('状态')->badge()->formatStateUsing(fn (string $state) => RentalApplication::STATUSES[$state] ?? $state)
                ->color(fn (string $state) => AdminStatus::color(RentalApplication::STATUSES[$state] ?? $state)),
            TextColumn::make('daily_cents')->label('每日租金')->money('USD', divideBy: 100),
            TextColumn::make('paid_days')->label('发放进度')
                ->state(fn (RentalApplication $record): string => $record->processedPayoutDays()." / $record->days")
                ->color('primary')
                ->description(fn (RentalApplication $record): ?string => $record->commission_paused_at ? '佣金已暂停' : null)
                ->url(fn (RentalApplication $record): string => static::getUrl('payout-progress', ['record' => $record])),
            TextColumn::make('review_reason')->label('拒绝原因')->limit(35)->toggleable(),
            TextColumn::make('created_at')->label('提交时间')->dateTime(timezone: 'Asia/Singapore')->sortable(),
        ])->filters([
            SelectFilter::make('status')->label('状态')->options(RentalApplication::STATUSES),
            SelectFilter::make('source')->label('来源')->options(['self' => '自带账号', 'shop' => '商城托管'])
                ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                    'self' => $query->doesntHave('shopItem'),
                    'shop' => $query->has('shopItem'),
                    default => $query,
                }),
        ])->recordActions([
            Action::make('details')->label('查看详情')
                ->modalHeading('出租申请详情')
                ->modalWidth('3xl')
                ->stickyModalHeader()
                ->stickyModalFooter()
                ->modalCancelActionLabel('关闭')
                ->schema([
                    Section::make('申请信息')->columns(['sm' => 2])->schema([
                        TextEntry::make('order_no')->label('订单编号')->copyable(),
                        TextEntry::make('status')->label('状态')->badge()
                            ->formatStateUsing(fn (string $state) => RentalApplication::STATUSES[$state] ?? $state)
                            ->color(fn (string $state) => AdminStatus::color(RentalApplication::STATUSES[$state] ?? $state)),
                        TextEntry::make('project_name')->label('项目'),
                        TextEntry::make('contacts')->label('联系方式')->state(self::contacts(...)),
                        TextEntry::make('created_at')->label('提交时间')->dateTime(timezone: 'Asia/Singapore')->placeholder('—'),
                        TextEntry::make('approved_at')->label('首次出租时间')->dateTime(timezone: 'Asia/Singapore')->placeholder('—'),
                        TextEntry::make('received_cents')->label('已发放')->money('USD', divideBy: 100),
                        TextEntry::make('terms_version')->label('条款版本')->placeholder('—'),
                        TextEntry::make('cancelled_at')->label('取消时间')->dateTime(timezone: 'Asia/Singapore')
                            ->visible(fn (RentalApplication $record): bool => $record->cancelled_at !== null),
                        TextEntry::make('review_reason')->label('拒绝原因')->columnSpanFull()
                            ->visible(fn (RentalApplication $record): bool => filled($record->review_reason)),
                    ]),
                    Section::make('会员与来源')->columns(['sm' => 2])->schema([
                        TextEntry::make('applicant')->label('提交会员')->columnSpanFull()
                            ->state(fn (RentalApplication $record): ?string => $record->user?->phone ?: $record->user?->name)
                            ->url(fn (RentalApplication $record): ?string => MemberResource::detailUrl($record->user))
                            ->placeholder('—'),
                        TextEntry::make('registration_origin')->label('注册 IP / 国家')
                            ->state(fn (RentalApplication $record): ?string => self::ipOrigin(
                                $record->user?->registration_ip, IpCountry::resolve($record->user?->registration_ip),
                            ))->placeholder('—'),
                        TextEntry::make('submission_origin')->label('提交 IP / 国家')
                            ->state(fn (RentalApplication $record): ?string => self::ipOrigin($record->submission_ip, $record->submission_country))
                            ->placeholder('未记录'),
                    ]),
                    Section::make('账号资料')->visible(fn (): bool => self::canOperate())->schema([
                        TextEntry::make('account_details')->hiddenLabel()->state(self::accountFields(...))
                            ->placeholder('无申请字段'),
                        TextEntry::make('mail_review_result')->label('AI 审核结果')->badge()
                            ->state(fn (RentalApplication $record) => match ($record->mail_review_result) {
                                'success' => '成功', 'failed' => '失败', default => '待审核',
                            })->visible(fn (RentalApplication $record) => filled($record->mailbox_provider)),
                        TextEntry::make('mail_review_reason')->label('审核说明')->visible(fn (RentalApplication $record) => filled($record->mail_review_reason)),
                    ]),
                ])->modal()->modalSubmitAction(false)->extraModalFooterActions([
                    Action::make('mail')->label('查看邮件详情')
                        ->visible(fn (RentalApplication $record) => self::canOperate() && filled($record->mailbox_provider))
                        ->url(fn (RentalApplication $record) => self::getUrl('mail', ['record' => $record])),
                    Action::make('approve')->label('通过')->color('success')->requiresConfirmation()
                        ->visible(fn (RentalApplication $record) => $record->status === 'pending')
                        ->authorize(fn (): bool => self::canOperate())
                        ->cancelParentActions()
                        ->action(fn (RentalApplication $record, Action $action) => self::review($record, $action, true)),
                    Action::make('reject')->label('拒绝')->color('danger')
                        ->visible(fn (RentalApplication $record) => $record->status === 'pending')
                        ->authorize(fn (): bool => self::canOperate())
                        ->url(fn (RentalApplication $record): string => self::getUrl('reject', ['record' => $record])),
                    Action::make('cancel')->label('提前取消')->color('danger')->requiresConfirmation()
                        ->visible(fn (RentalApplication $record): bool => $record->status === 'active')
                        ->authorize(fn (): bool => self::canOperate())->cancelParentActions()
                        ->action(function (RentalApplication $record, Action $action): void {
                            try {
                                app(RentalWorkflow::class)->cancel($record->id, (int) Filament::auth()->id());
                                Notification::make()->title('订单已取消')->success()->send();
                            } catch (BusinessRule $exception) {
                                Notification::make()->title($exception->getMessage())->danger()->send();
                                $action->halt();
                            }
                        }),
                ]),
        ]);
    }

    private static function ipOrigin(?string $ip, ?string $country): ?string
    {
        return $ip || $country ? ($ip ?: '—').' / '.IpCountry::name($country) : null;
    }

    private static function canOperate(): bool
    {
        $administrator = Filament::auth()->user();

        return $administrator instanceof Administrator && $administrator->allows('rentals.manage');
    }

    private static function contacts(RentalApplication $record): HtmlString
    {
        $user = $record->user;
        $telegram = trim($user?->telegram ?? '');
        $whatsapp = trim($user?->whatsapp ?? '');

        return new HtmlString(view('filament.rental-contact-links', [
            'email' => $user?->email,
            'telegram' => preg_match('/\A@?[A-Za-z0-9_]{1,32}\z/', $telegram) ? ltrim($telegram, '@') : null,
            'whatsapp' => preg_match('/\A\+?[1-9][0-9]{6,14}\z/', $whatsapp) ? $whatsapp : null,
        ])->render());
    }

    private static function accountFields(RentalApplication $record): ?HtmlString
    {
        if (! self::canOperate()) {
            return null;
        }

        $fields = collect($record->application_fields ?? [])->keyBy('key')->all();
        $values = $record->account_data ?? [];

        if ($record->mailbox_provider) {
            $fields['email'] ??= ['key' => 'email', 'label' => '邮箱'];
            $values['email'] ??= $record->account_email;
        }
        if ($record->mailbox_provider === 'gmail') {
            $fields['app_password'] = ['key' => 'app_password', 'label' => '应用专用密码'];
            $values['app_password'] = $record->mailbox_credentials['app_password'] ?? null;
        } elseif ($record->mailbox_provider === 'outlook') {
            $fields['outlook_authorization'] = ['key' => 'outlook_authorization', 'label' => 'Outlook 授权', 'copyable' => false];
            $values['outlook_authorization'] = '提交时已授权';
        }

        foreach (array_diff_key($values, $fields) as $key => $value) {
            $fields[$key] = ['key' => $key, 'label' => $key];
        }
        if ($fields === []) {
            return null;
        }

        return new HtmlString(view('filament.rental-account-details', [
            'fields' => $fields,
            'values' => $values,
        ])->render());
    }

    private static function review(RentalApplication $record, Action $action, bool $approved, ?string $reason = null): void
    {
        try {
            app(RentalWorkflow::class)->review($record->id, (int) Filament::auth()->id(), $approved, $reason);
            Notification::make()->title('审核结果已保存')->success()->send();
        } catch (BusinessRule $exception) {
            Notification::make()->title($exception->getMessage())->danger()->send();
            $action->halt();
        }
    }

    public static function getPages(): array
    {
        return ['index' => ListRentalApplications::route('/'), 'reject' => RejectRentalApplication::route('/{record}/reject'),
            'mail' => ViewRentalMail::route('/{record}/mail'), 'payout-progress' => ViewRentalPayoutProgress::route('/{record}/payout-progress')];
    }
}

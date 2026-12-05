<?php

namespace App\Filament\Resources;

use App\Filament\Resources\MemberResource\Pages\ListMembers;
use App\Filament\Resources\MemberResource\Pages\ViewMember;
use App\Models\Administrator;
use App\Models\User;
use App\Services\BusinessRule;
use App\Services\MemberAdministration;
use App\Services\ChainAddress;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Grid;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use App\Services\Wallet;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MemberResource extends Resource
{
    protected static ?string $model = User::class;

    protected static ?string $modelLabel = '会员';

    protected static ?string $pluralModelLabel = '会员列表';

    protected static string|\UnitEnum|null $navigationGroup = '会员管理';

    private const EDITABLE_FIELDS = ['name', 'phone', 'phone_country', 'email', 'telegram', 'whatsapp'];

    private const PHONE_PATTERN = '/^\+[1-9][0-9]{6,14}$/D';

    public static function table(Table $table): Table
    {
        return $table->searchPlaceholder('搜索会员编号或账号')->columns([
            TextColumn::make('id')->label('编号')->searchable()->formatStateUsing(fn ($state) => '#'.$state),
            TextColumn::make('phone')->label('会员账号')->state(fn (User $record) => $record->phone ?: $record->name)
                ->searchable(['phone', 'name'])->weight('semibold')
                ->url(fn (User $record) => static::getUrl('view', ['record' => $record])),
            TextColumn::make('registration_ip')->label('注册 IP')->placeholder('—'),
            TextColumn::make('registration_country')->label('注册国家')->placeholder('—'),
            TextColumn::make('member_types')->label('会员类型')->badge()->state(fn (User $record) => self::types($record)),
            TextColumn::make('account_status')->label('账号状态')->badge()->state(fn (User $record) => $record->disabled_at ? '禁用' : '正常')
                ->color(fn (string $state) => $state === '禁用' ? 'danger' : 'success'),
            TextColumn::make('telegram')->label('Telegram')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('whatsapp')->label('WhatsApp')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('promotionChannel.name')->label('渠道')->placeholder('—'),
            TextColumn::make('inviter.phone')->label('上级手机号')->placeholder('—')->url(fn (User $record) => $record->inviter_id ? static::getUrl('view', ['record' => $record->inviter_id]) : null),
            TextColumn::make('invitees_count')->label('邀请人数')->counts('invitees'),
            TextColumn::make('effective_invitees')->label('有效人数')->state(fn (User $record) => $record->invitees()->whereNotNull('first_rental_at')->count()),
            TextColumn::make('balance_cents')->label('当前余额')->money('USD', divideBy: 100)->visible(fn () => Filament::auth()->user()?->allows('funds.view') ?? false),
            TextColumn::make('invite_code')->label('邀请码')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('created_at')->label('注册时间')->dateTime('m-d H:i', timezone: 'Asia/Singapore')->sortable()
                ->tooltip(fn (User $record) => $record->created_at?->timezone('Asia/Singapore')->format('Y-m-d H:i:s').' UTC+8'),
        ])->defaultSort('id', 'desc')->filters([
            SelectFilter::make('channel')->label('渠道')->relationship('promotionChannel', 'name'),
            SelectFilter::make('account_state')->label('账号状态')->options(['active' => '正常', 'disabled' => '禁用'])
                ->query(fn ($query, array $data) => match ($data['value'] ?? null) {
                    'active' => $query->whereNull('disabled_at'), 'disabled' => $query->whereNotNull('disabled_at'), default => $query,
                }),
        ], layout: FiltersLayout::AboveContent)->recordActionsColumnLabel('操作')->recordActions([
            ViewAction::make()->label('查看详情'),
            Action::make('edit')->label('编辑')
                ->authorize(fn () => Filament::auth()->user()?->allows('members.edit') ?? false)
                ->modalHeading('编辑会员资料')
                ->fillForm(fn (User $record): array => $record->only(self::EDITABLE_FIELDS))
                ->schema([
                    TextInput::make('name')->label('会员名')->required()->maxLength(80),
                    TextInput::make('phone')->label('登录手机号')->regex(self::PHONE_PATTERN)
                        ->unique(ignoreRecord: true)->required(fn (User $record): bool => filled($record->phone))
                        ->helperText('含国际区号，例如 +6581234567。修改后会员需重新登录。'),
                    TextInput::make('phone_country')->label('手机号国家／地区')->regex('/^[A-Z]{2}$/D')->maxLength(2)
                        ->helperText('使用两个大写字母，例如 SG。'),
                    TextInput::make('email')->label('邮箱')->email()->maxLength(255)->unique(ignoreRecord: true),
                    TextInput::make('telegram')->label('Telegram')->regex('/^@?[A-Za-z0-9_]{1,32}$/D'),
                    TextInput::make('whatsapp')->label('WhatsApp')->regex(self::PHONE_PATTERN),
                ])
                ->action(fn (User $record, array $data) => self::saveDetails($record, $data)),
        ]);
    }

    public static function memberActions(User $record): ActionGroup
    {
        return ActionGroup::make([
            Action::make('adjustBalance')->label('调整余额')->color('warning')
                ->authorize(fn () => Filament::auth()->user()?->allows('funds.adjust') ?? false)
                ->modalHeading('调整会员余额')
                ->modalDescription(fn (User $record): string => "会员 #{$record->id} {$record->name}，当前余额 ".number_format($record->balance_cents / 100, 2).' USD')
                ->modalSubmitActionLabel('确认调整')
                ->schema([
                    Hidden::make('operation_id')->default(fn (): string => (string) Str::uuid())->required()->rule('uuid'),
                    Select::make('direction')->label('调整方向')->options(['credit' => '加款', 'debit' => '扣款'])->required(),
                    TextInput::make('amount')->label('金额')->suffix('USD')->numeric()->step(0.01)->minValue(0.01)
                        ->regex('/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?$/D')->required(),
                    Textarea::make('reason')->label('调整原因')->required()->maxLength(500)->rows(3),
                ])
                ->action(fn (User $record, array $data, Action $action, Wallet $wallet) => self::adjustBalance($record, $data, $action, $wallet)),
            Action::make('resetLogin')->label('重置登录密码')->requiresConfirmation()
                ->authorize(fn () => Filament::auth()->user()?->allows('members.status') ?? false)
                ->action(function (User $record, MemberAdministration $service): void {
                    $password = $service->resetLogin(Filament::auth()->user(), $record);
                    Notification::make()->title('临时密码（30 分钟内有效）')->body($password)->persistent()->success()->send();
                }),
            Action::make('resetPayment')->label('重置支付密码')->requiresConfirmation()
                ->authorize(fn () => Filament::auth()->user()?->allows('members.status') ?? false)
                ->action(function (User $record, MemberAdministration $service): void {
                    $service->resetPayment(Filament::auth()->user(), $record);
                    Notification::make()->title('支付密码已重置')->success()->send();
                }),
            Action::make('payout')->label('编辑收款地址')
                ->authorize(fn () => Filament::auth()->user()?->allows('members.payout_address') ?? false)
                ->fillForm(fn (User $record) => $record->only('payout_address', 'payout_token', 'payout_network'))
                ->schema([
                    Select::make('payout_token')->label('币种')->options(['USDT' => 'USDT', 'USDC' => 'USDC'])->required(),
                    Select::make('payout_network')->label('网络')->options(['BEP20' => 'BEP20', 'TRC20' => 'TRC20'])->required(),
                    TextInput::make('payout_address')->label('地址')->required(),
                ])->action(function (User $record, array $data): void {
                    $address = ChainAddress::normalize($data['payout_network'], $data['payout_address']);
                    if ($address === null) {
                        throw ValidationException::withMessages(['mountedActions.0.data.payout_address' => '地址与网络不匹配。']);
                    }
                    $record->forceFill(array_replace($data, ['payout_address' => $address]))->save();
                }),
            Action::make('changeStatus')->label(fn (User $record) => $record->disabled_at ? '恢复账号' : '禁用账号')
                ->authorize(fn () => Filament::auth()->user()?->allows('members.status') ?? false)
                ->schema([Textarea::make('reason')->label('原因')->required()->maxLength(500)])
                ->action(fn (User $record, array $data, MemberAdministration $service) => $service->changeStatus(Filament::auth()->user(), $record, ! $record->disabled_at, $data['reason'])),
        ])->label('更多操作')->button()->record($record);

    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(['default' => 1, 'xl' => 2])->schema([
            Section::make('账号信息')->icon('heroicon-o-identification')->schema([
                TextEntry::make('id')->label('会员 ID'), TextEntry::make('phone')->label('手机号'),
                TextEntry::make('name')->label('会员名'), TextEntry::make('email')->label('邮箱'),
                TextEntry::make('telegram')->label('Telegram'), TextEntry::make('whatsapp')->label('WhatsApp'),
                TextEntry::make('registration_ip')->label('注册 IP'), TextEntry::make('registration_country')->label('注册国家'),
                TextEntry::make('created_at')->label('注册时间')->dateTime(timezone: 'Asia/Singapore'),
                TextEntry::make('last_login_at')->label('最后登录')->dateTime(timezone: 'Asia/Singapore'),
            ])->columns(2),
            Section::make('资金和收款信息')->icon('heroicon-o-wallet')->visible(fn () => Filament::auth()->user()?->allows('funds.view') ?? false)->schema([
                TextEntry::make('balance_cents')->label('可用余额')->money('USD', divideBy: 100)->size('lg')->weight('semibold')->columnSpanFull(),
                TextEntry::make('payout_token')->label('币种'), TextEntry::make('payout_network')->label('网络'),
                TextEntry::make('payout_address')->label('收款地址')->copyable()->columnSpanFull(),
            ])->columns(2),
            Section::make('来源与邀请')->icon('heroicon-o-user-group')->schema([
                TextEntry::make('promotionChannel.name')->label('来源渠道'),
                TextEntry::make('inviter.phone')->label('上级手机号')->url(fn (User $record) => $record->inviter_id ? static::getUrl('view', ['record' => $record->inviter_id]) : null),
                TextEntry::make('invitees_count')->label('邀请人数')->state(fn (User $record) => $record->invitees()->count()),
                TextEntry::make('effective_invitees')->label('有效人数')->state(fn (User $record) => $record->invitees()->whereNotNull('first_rental_at')->count()),
            ])->columns(['default' => 2, 'lg' => 4])->columnSpanFull(),
            ])->columnSpanFull(),
        ]);
    }

    private static function types(User $member): array
    {
        $types = [];
        if (DB::table('shop_orders')->where('user_id', $member->id)->exists()) {
            $types[] = '购买会员';
        }
        if ($member->first_rental_at) {
            $types[] = '出租会员';
        }

        return $types ?: ['普通会员'];
    }

    private static function saveDetails(User $record, array $data): void
    {
        DB::transaction(function () use ($record, $data): void {
            $member = User::query()->lockForUpdate()->findOrFail($record->id);
            $member->fill(array_intersect_key($data, array_flip(self::EDITABLE_FIELDS)));
            if (filled($member->telegram)) {
                $member->telegram = ltrim($member->telegram, '@');
            }
            if ($member->isDirty('email')) {
                $member->email_verified_at = null;
            }
            if ($member->isDirty('phone')) {
                DB::table('member_api_tokens')->where('user_id', $member->id)->delete();
            }
            $member->save();
        }, 3);

        Notification::make()->title('会员资料已保存')->success()->send();
    }

    private static function adjustBalance(User $record, array $data, Action $action, Wallet $wallet): void
    {
        $administrator = Filament::auth()->user();
        abort_unless($administrator instanceof Administrator && $administrator->allows('funds.adjust'), 403);
        [$whole, $fraction] = array_pad(explode('.', (string) $data['amount'], 2), 2, '');
        $cents = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
        $reference = "member-adjustment:{$administrator->id}:{$data['operation_id']}";
        $metadata = [
            'administrator_id' => $administrator->id,
            'administrator_name' => $administrator->name,
            'reason' => $data['reason'],
        ];

        try {
            if ($data['direction'] === 'credit') {
                $wallet->credit($record->id, $cents, 'manual_adjustment', $reference, $metadata);
            } else {
                $wallet->debit($record->id, $cents, 'manual_adjustment', $reference, $metadata);
            }
        } catch (BusinessRule $exception) {
            throw ValidationException::withMessages([
                "mountedActions.{$action->getNestingIndex()}.data.amount" => $exception->getMessage(),
            ]);
        }

        Notification::make()->title('余额调整已入账')->success()->send();
    }

    public static function getPages(): array
    {
        return ['index' => ListMembers::route('/'), 'view' => ViewMember::route('/{record}')];
    }
}

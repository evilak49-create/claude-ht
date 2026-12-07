<?php

namespace App\Filament\Resources;

use App\Filament\AdminResource;
use App\Filament\AdminStatus;
use App\Filament\Resources\MemberResource\Pages\ListMembers;
use App\Filament\Resources\MemberResource\Pages\AdjustMemberBalance;
use App\Filament\Resources\MemberResource\Pages\ChangeMemberStatus;
use App\Filament\Resources\MemberResource\Pages\ViewMember;
use App\Models\Administrator;
use App\Models\User;
use App\Services\IpCountry;
use App\Services\MemberAdministration;
use App\Services\ChainAddress;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Grid;
use Filament\Tables\Filters\SelectFilter;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MemberResource extends AdminResource
{
    protected static ?string $model = User::class;

    protected static ?string $modelLabel = '会员';

    protected static ?string $pluralModelLabel = '会员列表';

    protected static string|\UnitEnum|null $navigationGroup = '会员管理';

    protected static string $recordDateLabel = '注册日期';

    private const EDITABLE_FIELDS = ['name', 'phone', 'phone_country', 'email', 'telegram', 'whatsapp'];

    private const PHONE_PATTERN = '/^\+[1-9][0-9]{6,14}$/D';

    public static function detailUrl(?User $member): ?string
    {
        if ($member === null || ! static::canView($member)) {
            return null;
        }

        return static::getUrl('view', ['record' => $member]);
    }

    public static function table(Table $table): Table
    {
        return $table->searchPlaceholder('搜索会员编号或账号')
            ->modifyQueryUsing(fn (Builder $query) => $query->withCount([
                'invitees',
                'invitees as effective_invitees_count' => fn (Builder $invitees) => $invitees->whereNotNull('first_rental_at'),
            ]))->columns([
            TextColumn::make('id')->label('编号')->searchable()->formatStateUsing(fn ($state) => '#'.$state),
            TextColumn::make('phone')->label('会员账号')->state(fn (User $record) => $record->phone ?: $record->name)
                ->searchable(['phone', 'name'])->weight('semibold')
                ->url(fn (User $record) => static::detailUrl($record)),
            TextColumn::make('registration_origin')->label('IP / 国家')
                ->state(fn (User $record): string => ($record->registration_ip ?: '—').' / '.IpCountry::name($record->registration_country)),
            TextColumn::make('member_types')->label('会员类型')->badge()->state(fn (User $record) => self::types($record)),
            TextColumn::make('account_status')->label('账号状态')->badge()->state(fn (User $record) => $record->disabled_at ? '禁用' : '正常')
                ->color(AdminStatus::color(...)),
            TextColumn::make('telegram')->label('Telegram')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('whatsapp')->label('WhatsApp')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('promotionChannel.name')->label('渠道')->placeholder('—'),
            TextColumn::make('inviter.phone')->label('上级手机号')->placeholder('—')
                ->state(fn (User $record): ?string => $record->inviter?->phone ?: $record->inviter?->name)
                ->url(fn (User $record) => static::detailUrl($record->inviter)),
            TextColumn::make('invitation_counts')->label('邀请人数 / 有效人数')
                ->state(fn (User $record): string => $record->invitees_count.' / '.$record->effective_invitees_count),
            TextColumn::make('balance_cents')->label('当前余额')->money('USD', divideBy: 100)->visible(fn () => Filament::auth()->user()?->allows('funds.view') ?? false),
            TextColumn::make('invite_code')->label('邀请码')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('created_at')->label('注册时间')->dateTime('m-d H:i', timezone: 'Asia/Singapore')->sortable()
                ->tooltip(fn (User $record) => $record->created_at?->timezone('Asia/Singapore')->format('Y-m-d H:i:s').' UTC+8'),
        ])->filters([
            SelectFilter::make('channel')->label('渠道')->relationship('promotionChannel', 'name'),
            SelectFilter::make('account_state')->label('账号状态')->options(['active' => '正常', 'disabled' => '禁用'])
                ->query(fn ($query, array $data) => match ($data['value'] ?? null) {
                    'active' => $query->whereNull('disabled_at'), 'disabled' => $query->whereNotNull('disabled_at'), default => $query,
                }),
        ])->recordActionsColumnLabel('操作')->recordActions([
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
                    Select::make('phone_country')->label('手机号国家／地区')->searchable()
                        ->options(fn (User $record): array => IpCountry::options() + ($record->phone_country
                            ? [$record->phone_country => IpCountry::name($record->phone_country)]
                            : [])),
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
                ->url(fn (User $record): string => self::getUrl('adjust-balance', ['record' => $record])),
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
                ->url(fn (User $record): string => self::getUrl('change-status', ['record' => $record])),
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
                TextEntry::make('registration_ip')->label('注册 IP'),
                TextEntry::make('registration_country')->label('注册国家')->formatStateUsing(fn (?string $state): string => IpCountry::name($state))->placeholder('—'),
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
                TextEntry::make('inviter.phone')->label('上级手机号')
                    ->state(fn (User $record): ?string => $record->inviter?->phone ?: $record->inviter?->name)
                    ->url(fn (User $record) => static::detailUrl($record->inviter)),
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

    public static function getPages(): array
    {
        return [
            'index' => ListMembers::route('/'),
            'view' => ViewMember::route('/{record}'),
            'adjust-balance' => AdjustMemberBalance::route('/{record}/adjust-balance'),
            'change-status' => ChangeMemberStatus::route('/{record}/change-status'),
        ];
    }
}

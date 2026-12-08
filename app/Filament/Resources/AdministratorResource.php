<?php

namespace App\Filament\Resources;

use App\Filament\AdminResource;
use App\Filament\AdminStatus;
use App\Filament\Resources\AdministratorResource\Pages\ManageAdministrators;
use App\Models\Administrator;
use App\Services\AdministratorAccounts;
use App\Support\AdminAccess;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Validation\ValidationException;
use UnitEnum;

class AdministratorResource extends AdminResource
{
    protected static ?string $model = Administrator::class;

    protected static ?string $modelLabel = '后台账号';

    protected static ?string $navigationLabel = '后台账号';

    protected static string|UnitEnum|null $navigationGroup = '系统管理';

    protected static ?int $navigationSort = 10;

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('username')->label('账号')->searchable()->placeholder('未设置'),
            TextColumn::make('name')->label('姓名')->searchable(),
            TextColumn::make('role')->label('角色')->badge()->formatStateUsing(fn (string $state) => AdminAccess::ROLES[$state] ?? $state),
            TextColumn::make('enabled')->label('状态')->badge()->formatStateUsing(fn ($state) => $state ? '启用' : '禁用')
                ->color(fn ($state) => AdminStatus::color($state ? '启用' : '禁用')),
            TextColumn::make('totp_status')->label('Google Authenticator')->badge()
                ->state(fn (Administrator $record) => filled($record->getAppAuthenticationSecret()) ? '已绑定' : ($record->requires_totp ? '待绑定' : '未绑定'))
                ->color(AdminStatus::color(...)),
            TextColumn::make('allowlist')->label('IP 白名单')->wrap()
                ->state(fn (Administrator $record) => empty($record->ip_allowlist) ? '不限' : implode('、', $record->ip_allowlist)),
            TextColumn::make('last_login_at')->label('最近登录')->dateTime('Y-m-d H:i:s')->sortable()->placeholder('尚无记录'),
            TextColumn::make('last_login_ip')->label('最近登录 IP')->placeholder('尚无记录'),
        ])->filters([
            SelectFilter::make('role')->label('角色')->options(AdminAccess::ROLES),
            SelectFilter::make('enabled')->label('状态')->options([1 => '启用', 0 => '禁用']),
        ])->headerActions([
            Action::make('createAccount')->label('新增后台账号')->schema(static::accountFields())
                ->authorize(fn () => AdminAccess::allows('system.manage'))
                ->action(function (array $data): void {
                    $password = app(AdministratorAccounts::class)->create(static::actor(), $data);
                    static::showTemporaryPassword($password);
                }),
        ])->recordActions([
            Action::make('editAccount')->label('编辑')->schema(fn (Administrator $record) => static::accountFields($record))
                ->authorize(fn () => AdminAccess::allows('system.manage'))
                ->fillForm(fn (Administrator $record) => [
                    'username' => $record->username, 'name' => $record->name, 'email' => $record->email,
                    'role' => $record->role, 'ip_allowlist' => implode("\n", $record->ip_allowlist ?? []),
                ])->action(function (Administrator $record, array $data): void {
                    app(AdministratorAccounts::class)->edit(static::actor(), $record, $data);
                    Notification::make()->success()->title('后台账号已更新')->send();
                }),
            Action::make('changePassword')->label('修改账号密码')->modalHeading('修改账号密码')
                ->modalDescription(fn (Administrator $record): string => '正在修改 '.($record->username ?: $record->name).' 的登录密码。保存后，该账号需要重新登录。')
                ->modalSubmitActionLabel('保存新密码')
                ->authorize(fn () => AdminAccess::allows('system.manage'))
                ->schema([
                    TextInput::make('password')->label('新密码')->password()->autocomplete('new-password')->required()
                        ->maxLength(72)->rules(fn (): array => AdministratorAccounts::passwordRules())->helperText('至少 12 个字符。'),
                    TextInput::make('password_confirmation')->label('确认新密码')->password()->autocomplete('new-password')
                        ->required()->same('password')->validationMessages(['same' => '两次输入的新密码不一致。'])->dehydrated(false),
                ])
                ->action(function (Administrator $record, array $data): void {
                    app(AdministratorAccounts::class)->changePassword(static::actor(), $record, $data['password']);
                    Notification::make()->success()->title('后台账号密码已修改')->send();
                }),
            Action::make('resetTotp')->label('重置验证器')->requiresConfirmation()
                ->authorize(fn () => AdminAccess::allows('system.manage'))
                ->action(function (Administrator $record): void {
                    app(AdministratorAccounts::class)->resetTotp(static::actor(), $record);
                    Notification::make()->success()->title('验证器已重置，下次登录需重新绑定')->send();
                }),
            Action::make('toggleAccount')->label(fn (Administrator $record) => $record->enabled ? '禁用' : '启用')
                ->requiresConfirmation()->color(fn (Administrator $record) => $record->enabled ? 'danger' : 'success')
                ->authorize(fn () => AdminAccess::allows('system.manage'))
                ->action(function (Administrator $record): void {
                    app(AdministratorAccounts::class)->setEnabled(static::actor(), $record, ! $record->enabled);
                    Notification::make()->success()->title('后台账号状态已更新')->send();
                }),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageAdministrators::route('/')];
    }

    private static function accountFields(?Administrator $account = null): array
    {
        return [
            TextInput::make('username')->label('账号')->required()->maxLength(64)->regex('/\A[a-zA-Z0-9_.-]+\z/')
                ->rule(static::uniqueIdentity('username', $account)),
            TextInput::make('name')->label('姓名')->required()->maxLength(120),
            TextInput::make('email')->label('邮箱')->email()->maxLength(255)
                ->rule(static::uniqueIdentity('email', $account)),
            Select::make('role')->label('角色')->options(AdminAccess::ROLES)->required(),
            Textarea::make('ip_allowlist')->label('IP 白名单')->rows(3)->maxLength(4096)
                ->helperText('支持 IPv4、IPv6 和 CIDR 网段，可用逗号或换行分隔。留空时允许任意 IP。')
                ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                    try {
                        AdministratorAccounts::parseAllowlist($value);
                    } catch (ValidationException $exception) {
                        $fail($exception->errors()['ip_allowlist'][0]);
                    }
                }),
        ];
    }

    private static function uniqueIdentity(string $column, ?Administrator $account): Closure
    {
        return fn (): Closure => function (string $attribute, mixed $value, Closure $fail) use ($column, $account): void {
            $query = Administrator::query()->whereRaw("LOWER({$column}) = ?", [mb_strtolower(trim($value))]);
            if ($account !== null) {
                $query->whereKeyNot($account->id);
            }
            if ($query->exists()) {
                $fail($column === 'email' ? '该邮箱已使用。' : '该账号已使用。');
            }
        };
    }

    private static function actor(): Administrator
    {
        $actor = Filament::auth()->user();
        abort_unless($actor instanceof Administrator, 403);

        return $actor;
    }

    private static function showTemporaryPassword(string $password): void
    {
        Notification::make()->success()->persistent()->title('临时密码 · 仅此一次显示')
            ->body($password)->send();
    }
}

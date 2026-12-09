<?php

namespace App\Filament\Resources;

use App\Filament\AdminResource;
use App\Filament\Forms\PublicImageUpload;
use App\Filament\Resources\RentalProjectResource\Pages\CreateRentalProject;
use App\Filament\Resources\RentalProjectResource\Pages\EditRentalProject;
use App\Filament\Resources\RentalProjectResource\Pages\ManageRentalProjects;
use App\Models\HelpArticle;
use App\Models\Administrator;
use App\Models\RentalProject;
use App\Services\ContentCatalog;
use App\Services\RentalMailRules;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RentalProjectResource extends AdminResource
{
    protected static ?string $model = RentalProject::class;

    protected static ?string $modelLabel = '出租项目';

    protected static ?string $pluralModelLabel = '出租项目';

    protected static string|\UnitEnum|null $navigationGroup = '出租管理';

    protected static ?int $navigationSort = 10;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('项目名称（简体中文）')->required()->maxLength(255),
            PublicImageUpload::make('icon_url')->label('项目图标')->directory('images/rental-projects'),
            RichEditor::make('description')->label('商品描述（简体中文）')->maxLength(4000)->columnSpanFull()
                ->helperText('保存中文后，系统会为已启用的语言安排自动翻译。')
                ->formatStateUsing(fn (?string $state): ?string => filled($state) ? HelpArticle::bodyHtml($state) : null)
                ->toolbarButtons([['bold', 'italic', 'link'], ['h2', 'h3', 'bulletList', 'orderedList'], ['undo', 'redo']]),
            Select::make('registration_tutorial_id')->label('账号注册教程')
                ->relationship('registrationTutorial', 'title', fn (Builder $query) => $query
                    ->where('published', true)->where('type', HelpArticle::REGISTRATION_TUTORIAL))
                ->searchable()->helperText('请先在内容管理的文章中心发布注册教程，再选择对应文章。留空时，前台显示通用注册步骤。'),
            self::usd('cost_cents', '账号参考成本', 0),
            self::usd('sale_price_cents', '商城售价', 0.01)->live(onBlur: true)
                ->helperText('开放申请且设置售价的项目可在商城购买。'),
            self::usd('pickup_fee_cents', '每个账号提货费', 0)
                ->required(fn (\Filament\Schemas\Components\Utilities\Get $get): bool => filled($get('sale_price_cents')))
                ->helperText('免费提货请填写 0。'),
            self::usd('daily_cents', '每日佣金', 0.01)->required(),
            TextInput::make('days')->label('发放天数')->integer()->minValue(1)->maxValue(3650)->default(30)->required(),
            TextInput::make('minimum_subscription_days')->label('最低有效天数')->integer()->minValue(0)->maxValue(3650)->default(0)->required(),
            TextInput::make('official_mail_domain')->label('官方邮件')->maxLength(253)
                ->rule('regex:/\A(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}\z/i')
                ->dehydrateStateUsing(fn (?string $state): ?string => filled($state) ? strtolower(trim($state)) : null)
                ->helperText('填写官方发件域名，例如 example.com。配置后，自带账号申请使用邮箱流程。'),
            TextInput::make('subscription_date_pattern')->label('日期正则')->maxLength(1000)
                ->rules([fn (): \Closure => function ($attribute, $value, $fail): void {
                    if (@preg_match(RentalMailRules::pattern($value), '') === false) {
                        $fail('日期正则格式无效。');
                    }
                }])->helperText('填写正则表达式正文，用第一个捕获组提取日期。'),
            TextInput::make('official_invitation_pattern')->label('链接正则')->maxLength(1000)
                ->rules([fn (): \Closure => function ($attribute, $value, $fail): void {
                    if (@preg_match(RentalMailRules::pattern($value), '') === false) {
                        $fail('链接正则格式无效。');
                    }
                }])->helperText('填写官方邀请或委托授权链接的正则表达式。'),
            TextInput::make('sort_order')->label('排序')->integer()->minValue(0)->maxValue(1000000)->default(0)->required(),
            Toggle::make('is_open')->label('开放申请')->default(true),
            Toggle::make('shop_rental_enabled')->label('允许商城商品出租')->default(true)
                ->helperText('关闭后，会员购买该商品后仅可提货。'),
            Toggle::make('show_on_home')->label('在首页展示')->default(true),
            Repeater::make('application_fields')->label('申请字段')->default(RentalProject::DEFAULT_FIELDS)->maxItems(50)->columns(4)->columnSpanFull()
                ->helperText('拖动调整顺序。字段标识仅允许小写字母、数字及下划线。')
                ->schema([
                    TextInput::make('key')->label('字段标识')->required()->regex('/^[a-z][a-z0-9_]{0,39}$/D')->distinct(),
                    TextInput::make('label')->label('显示名称')->required()->maxLength(100),
                    Select::make('type')->label('输入类型')->options([
                        'text' => '文本', 'textarea' => '多行文本', 'password' => '密码', 'email' => '邮件', 'number' => '数字',
                    ])->required()->default('text'),
                    Toggle::make('required')->label('必填')->default(true),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->modifyQueryUsing(fn (Builder $query) => $query->withCount([
            'rentalApplications as rental_member_count' => fn (Builder $applications) => $applications
                ->whereNotNull('approved_at')->select(DB::raw('count(distinct user_id)')),
            'shopOrders as purchase_member_count' => fn (Builder $orders) => $orders->select(DB::raw('count(distinct user_id)')),
        ]))->columns([
            TextColumn::make('id')->label('ID')->sortable(),
            TextColumn::make('name')->label('项目名称')->searchable(),
            TextColumn::make('daily_cents')->label('每日佣金')->money('USD', divideBy: 100),
            TextColumn::make('total_cents')->label('预计总佣金')
                ->state(fn (RentalProject $record): int => $record->daily_cents * $record->days)->money('USD', divideBy: 100),
            TextColumn::make('rental_member_count')->label('出租人数')->numeric(),
            TextColumn::make('purchase_member_count')->label('购买人数')->numeric(),
            TextColumn::make('sort_order')->label('排序')->sortable(),
            IconColumn::make('is_open')->label('开放')->boolean(),
            IconColumn::make('shop_rental_enabled')->label('允许商城出租')->boolean(),
            IconColumn::make('show_on_home')->label('首页展示')->boolean(),
        ])->recordActions([
            EditAction::make()->authorize(fn (): bool => self::canManage()),
            Action::make('disable')->label('停用')->color('warning')->requiresConfirmation()
                ->authorize(fn (): bool => self::canManage())
                ->visible(fn (RentalProject $record): bool => $record->is_open)
                ->action(fn (RentalProject $record) => $record->update(['is_open' => false])),
            Action::make('remove')->label('删除')->color('danger')->requiresConfirmation()
                ->authorize(fn (): bool => self::canManage())
                ->visible(fn (RentalProject $record): bool => self::canRemove($record))
                ->action(function (RentalProject $record): void {
                    DB::transaction(function () use ($record): void {
                        $project = RentalProject::query()->lockForUpdate()->findOrFail($record->id);
                        if (! self::canRemove($project)) {
                            throw ValidationException::withMessages(['project' => '已有申请或购买记录，请停用项目。']);
                        }
                        $project->delete();
                    }, 3);
                }),
        ]);
    }

    public static function canManage(): bool
    {
        $administrator = Filament::auth()->user();

        return $administrator instanceof Administrator && $administrator->allows('projects.manage');
    }

    public static function canCreate(): bool
    {
        return self::canManage();
    }

    public static function canEdit(Model $record): bool
    {
        return self::canManage();
    }

    public static function normalize(array $data): array
    {
        $data['cost_cents'] ??= 0;
        $data['description'] = filled($data['description'] ?? null) ? HelpArticle::bodyForStorage($data['description']) : null;
        if (isset($data['sale_price_cents']) && ! isset($data['pickup_fee_cents'])) {
            throw ValidationException::withMessages(['data.pickup_fee_cents' => '设置商城售价后，请填写每个账号的提货费。']);
        }

        return $data;
    }

    private static function canRemove(RentalProject $record): bool
    {
        return ! $record->rentalApplications()->exists() && ! $record->shopOrders()->exists();
    }

    private static function usd(string $name, string $label, float $minimum): TextInput
    {
        return TextInput::make($name)->label($label)->prefix('USD')->numeric()->minValue($minimum)->maxValue(1000000000)
            ->rule('decimal:0,2')
            ->formatStateUsing(fn ($state): ?float => $state === null ? null : $state / 100)
            ->dehydrateStateUsing(fn ($state): ?int => blank($state) ? null : (int) round((float) $state * 100));
    }

    public static function publish(RentalProject $record): void
    {
        $content = app(ContentCatalog::class);
        $content->publish("rental_projects.{$record->id}.name", $record->name, retryMissingTranslations: true);
        $content->publish("rental_projects.{$record->id}.description", $record->description ?? '', retryMissingTranslations: true);
        foreach ($record->application_fields as $field) {
            $content->publish("rental_projects.{$record->id}.fields.{$field['key']}", $field['label'], retryMissingTranslations: true);
        }
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageRentalProjects::route('/'),
            'create' => CreateRentalProject::route('/create'),
            'edit' => EditRentalProject::route('/{record}/edit'),
        ];
    }
}

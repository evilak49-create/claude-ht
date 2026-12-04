<?php

namespace App\Filament\Resources;

use App\Filament\Forms\PublicImageUpload;
use App\Filament\Resources\RentalProjectResource\Pages\ManageRentalProjects;
use App\Models\HelpArticle;
use App\Models\RentalProject;
use App\Services\ContentCatalog;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class RentalProjectResource extends Resource
{
    protected static ?string $model = RentalProject::class;

    protected static ?string $modelLabel = '出租项目';

    protected static ?string $pluralModelLabel = '出租项目';

    protected static string|\UnitEnum|null $navigationGroup = '出租与商城';

    protected static ?int $navigationSort = 10;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('项目名称（简体中文）')->required()->maxLength(255),
            PublicImageUpload::make('icon_url')->label('项目图标')->directory('images/rental-projects'),
            Select::make('registration_tutorial_id')->label('账号注册教程')
                ->relationship('registrationTutorial', 'title', fn (Builder $query) => $query
                    ->where('published', true)->where('type', HelpArticle::REGISTRATION_TUTORIAL))
                ->searchable()->helperText('请先在内容管理的文章中心发布注册教程，再选择对应文章。留空时，前台显示通用注册步骤。'),
            TextInput::make('cost_cents')->label('账号参考成本（USD 分）')->integer()->minValue(0)->maxValue(100000000000)->default(0)->required(),
            TextInput::make('sale_price_cents')->label('商城售价（USD 分）')->integer()->minValue(1)->maxValue(100000000000)->helperText('开放出租且设置售价的项目会出现在商城。'),
            TextInput::make('pickup_fee_cents')->label('每个账号提货费（USD 分）')->integer()->minValue(0)->maxValue(100000000000)->default(2500)->required(),
            TextInput::make('daily_cents')->label('每日租金（USD 分）')->integer()->minValue(1)->maxValue(100000000000)->required(),
            TextInput::make('days')->label('发放天数')->integer()->minValue(1)->maxValue(3650)->required(),
            TextInput::make('sort_order')->label('排序')->integer()->minValue(0)->maxValue(1000000)->default(0)->required(),
            Toggle::make('is_open')->label('开放申请')->default(false),
            Toggle::make('show_on_home')->label('关闭申请时在首页展示')->default(false),
            Repeater::make('application_fields')->label('申请字段')->defaultItems(0)->maxItems(50)->columns(4)->columnSpanFull()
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
        return $table->columns([
            TextColumn::make('name')->label('项目名称')->searchable(),
            TextColumn::make('cost_cents')->label('参考成本')->money('USD', divideBy: 100),
            TextColumn::make('sale_price_cents')->label('商城售价')->money('USD', divideBy: 100),
            TextColumn::make('pickup_fee_cents')->label('单个提货费')->money('USD', divideBy: 100),
            TextColumn::make('daily_cents')->label('每日租金')->money('USD', divideBy: 100),
            TextColumn::make('days')->label('周期'),
            TextColumn::make('sort_order')->label('排序')->sortable(),
            IconColumn::make('is_open')->label('开放')->boolean(),
            IconColumn::make('show_on_home')->label('首页预览')->boolean(),
        ])->defaultSort('sort_order')->recordActions([
            EditAction::make()->using(function (RentalProject $record, array $data): RentalProject {
                $record->update($data);
                self::publish($record);

                return $record;
            })->databaseTransaction(),
        ]);
    }

    public static function publish(RentalProject $record): void
    {
        $content = app(ContentCatalog::class);
        $content->publish("rental_projects.{$record->id}.name", $record->name);
        foreach ($record->application_fields as $field) {
            $content->publish("rental_projects.{$record->id}.fields.{$field['key']}", $field['label']);
        }
    }

    public static function getPages(): array
    {
        return ['index' => ManageRentalProjects::route('/')];
    }
}

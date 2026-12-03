<?php

namespace App\Filament\Resources;

use App\Filament\Forms\PublicImageUpload;
use App\Filament\Resources\InvestmentProjectResource\Pages\ManageInvestmentProjects;
use App\Models\InvestmentProject;
use App\Services\ContentCatalog;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class InvestmentProjectResource extends Resource
{
    protected static ?string $model = InvestmentProject::class;

    protected static ?string $modelLabel = '投资项目';

    protected static ?string $pluralModelLabel = '投资项目';

    protected static string|\UnitEnum|null $navigationGroup = '出租与投资';

    protected static ?int $navigationSort = 30;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('项目名称（简体中文）')->required()->maxLength(255),
            PublicImageUpload::make('icon_url')->label('项目图标')->directory('images/investment-projects'),
            TextInput::make('price_cents')->label('每份投入（USD 分）')->integer()->minValue(1)->maxValue(100000000000)->required(),
            TextInput::make('daily_cents')->label('每份每日到账（USD 分）')->integer()->minValue(1)->maxValue(100000000000)->required(),
            TextInput::make('days')->label('发放天数')->integer()->minValue(1)->maxValue(3650)->required(),
            TextInput::make('sort_order')->label('排序')->integer()->minValue(0)->maxValue(1000000)->default(0)->required(),
            Toggle::make('is_open')->label('开放投资')->default(false),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->label('项目名称')->searchable(),
            TextColumn::make('price_cents')->label('每份投入')->money('USD', divideBy: 100),
            TextColumn::make('daily_cents')->label('每份每日到账')->money('USD', divideBy: 100),
            TextColumn::make('days')->label('周期'),
            TextColumn::make('sort_order')->label('排序')->sortable(),
            IconColumn::make('is_open')->label('开放')->boolean(),
        ])->defaultSort('sort_order')->recordActions([
            EditAction::make()->using(function (InvestmentProject $record, array $data): InvestmentProject {
                $record->update($data);
                self::publish($record);

                return $record;
            })->databaseTransaction(),
        ]);
    }

    public static function publish(InvestmentProject $record): void
    {
        app(ContentCatalog::class)->publish("investment_projects.{$record->id}.name", $record->name);
    }

    public static function getPages(): array
    {
        return ['index' => ManageInvestmentProjects::route('/')];
    }
}

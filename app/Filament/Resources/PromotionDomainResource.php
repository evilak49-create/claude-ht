<?php

namespace App\Filament\Resources;

use App\Filament\AdminResource;
use App\Filament\Resources\PromotionDomainResource\Pages\ManagePromotionDomains;
use App\Models\PromotionDomain;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class PromotionDomainResource extends AdminResource
{
    protected static ?string $model = PromotionDomain::class;
    protected static ?string $pluralModelLabel = '域名列表';
    protected static string|\UnitEnum|null $navigationGroup = '推广管理';

    public static function canAccess(): bool
    {
        return auth('admin')->user()?->allows('promotions.manage') ?? false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('host')->label('域名')->required()->maxLength(253)->unique()
                ->regex('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D')->disabledOn('edit'),
            TextInput::make('note')->label('备注')->maxLength(255),
            Toggle::make('enabled')->label('启用')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('id')->label('ID'),
            TextColumn::make('host')->label('域名')->searchable()->copyable(),
            IconColumn::make('enabled')->label('启用')->boolean(),
            TextColumn::make('channels_count')->label('关联渠道数')->counts('channels')
                ->url(fn (PromotionDomain $record) => PromotionChannelResource::getUrl('index', ['tableFilters' => ['domain' => ['value' => $record->id]]])),
            TextColumn::make('note')->label('备注'),
            TextColumn::make('created_at')->label('添加时间')->dateTime(timezone: 'Asia/Singapore'),
        ])->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => ManagePromotionDomains::route('/')];
    }
}

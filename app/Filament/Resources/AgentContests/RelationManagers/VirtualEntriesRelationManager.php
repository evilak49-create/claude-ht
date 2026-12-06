<?php

namespace App\Filament\Resources\AgentContests\RelationManagers;

use App\Filament\Resources\AgentContests\AgentContestResource;
use App\Models\AgentContestVirtualEntry;
use App\Services\AgentContests;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use App\Filament\AdminDateFilter;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class VirtualEntriesRelationManager extends RelationManager
{
    protected static string $relationship = 'virtualEntries';

    protected static ?string $title = '虚拟参赛配置';

    public function isReadOnly(): bool
    {
        return ! AgentContestResource::canManage() || $this->getOwnerRecord()->ends_at->lte(now());
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('phone')->label('脱敏显示号码')->required()->maxLength(40)->placeholder('138****0000'),
            TextInput::make('initial_count')->label('初始人数')->required()->integer()->minValue(0)->maxValue(1000000000)
                ->default(0)->disabled(fn (?AgentContestVirtualEntry $record): bool => $record !== null && $this->getOwnerRecord()->starts_at->lte(now()))
                ->dehydrated(),
            TextInput::make('increment_base')->label('递增基数')->required()->integer()->minValue(0)->maxValue(1000000)
                ->helperText('每两小时增加基数乘以随机整数 0 至 3。'),
            Toggle::make('enabled')->label('启用')->default(true),
        ]);
    }

    public function table(Table $table): Table
    {
        return AdminDateFilter::configure($table)
            ->defaultSort('created_at', 'desc')
            ->filters([AdminDateFilter::make(label: '更新日期', column: 'last_updated_at')])->columns([
            TextColumn::make('phone')->label('显示号码')->searchable(),
            TextColumn::make('contest.number')->label('期号'),
            TextColumn::make('current_count')->label('模拟人数')->numeric(),
            TextColumn::make('increment_base')->label('递增基数')->numeric(),
            TextColumn::make('last_updated_at')->label('最近更新')->dateTime(timezone: 'Asia/Singapore'),
            IconColumn::make('enabled')->label('启用')->boolean(),
        ])->headerActions([
            CreateAction::make()->authorize(fn (): bool => ! $this->isReadOnly())
                ->using(fn (array $data): AgentContestVirtualEntry => app(AgentContests::class)->saveVirtualEntry($this->getOwnerRecord(), $data)),
        ])->recordActions([
            EditAction::make()->authorize(fn (): bool => ! $this->isReadOnly())
                ->using(fn (AgentContestVirtualEntry $record, array $data): AgentContestVirtualEntry => app(AgentContests::class)
                    ->saveVirtualEntry($this->getOwnerRecord(), $data, $record)),
        ]);
    }
}

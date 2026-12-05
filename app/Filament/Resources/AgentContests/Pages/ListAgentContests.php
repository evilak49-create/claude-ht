<?php

namespace App\Filament\Resources\AgentContests\Pages;

use App\Filament\Resources\AgentContests\AgentContestResource;
use App\Filament\Resources\AgentContests\RelationManagers\VirtualEntriesRelationManager;
use App\Models\AgentContest;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Select;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;

class ListAgentContests extends ListRecords
{
    protected static string $resource = AgentContestResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
            Action::make('virtualConfiguration')
                ->label('虚拟配置')
                ->icon(Heroicon::Cog6Tooth)
                ->color('gray')
                ->authorize(fn (): bool => AgentContestResource::canManage())
                ->modalHeading('虚拟配置')
                ->modalWidth(Width::Medium)
                ->modalSubmitActionLabel('打开配置')
                ->schema([
                    Select::make('contest_id')->label('期号')->required()->searchable()
                        ->options(fn (): array => AgentContest::query()->latest('starts_at')->latest('id')->pluck('number', 'id')->all())
                        ->noOptionsMessage('请先新增活动')
                        ->exists(AgentContest::class, 'id'),
                ])
                ->action(function (array $data): void {
                    $this->redirect(AgentContestResource::getUrl('view', [
                        'record' => $data['contest_id'],
                        'relation' => array_search(VirtualEntriesRelationManager::class, AgentContestResource::getRelations(), true),
                    ]));
                }),
        ];
    }
}

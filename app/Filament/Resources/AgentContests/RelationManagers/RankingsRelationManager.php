<?php

namespace App\Filament\Resources\AgentContests\RelationManagers;

use App\Filament\AdminDateFilter;
use App\Filament\Resources\MemberResource;
use App\Models\AgentContestRanking;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class RankingsRelationManager extends RelationManager
{
    protected static string $relationship = 'rankings';

    protected static ?string $title = '最终排名与领取';

    public function table(Table $table): Table
    {
        return AdminDateFilter::configure($table)
            ->modifyQueryUsing(fn (Builder $query) => $query->with('user'))
            ->filters([AdminDateFilter::make(label: '领取日期', column: 'claimed_at')])->columns([
            TextColumn::make('rank')->label('名次'),
            TextColumn::make('phone')->label('显示号码')->searchable()
                ->url(fn (AgentContestRanking $record): ?string => MemberResource::detailUrl($record->user)),
            TextColumn::make('user_id')->label('会员 ID')
                ->url(fn (AgentContestRanking $record): ?string => MemberResource::detailUrl($record->user))
                ->placeholder(fn (): string => $this->getOwnerRecord()->sequence === null ? '平台补位' : '虚拟账号 · 归属待定'),
            TextColumn::make('activated_count')->label('有效激活人数'),
            TextColumn::make('prize_cents')->label('名次奖金')->money('USD', divideBy: 100),
            TextColumn::make('claimed_at')->label('领取时间')->dateTime(),
        ])->defaultSort('rank');
    }
}

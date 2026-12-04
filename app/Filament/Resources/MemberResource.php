<?php

namespace App\Filament\Resources;

use App\Filament\Resources\MemberResource\Pages\ListMembers;
use App\Models\User;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class MemberResource extends Resource
{
    protected static ?string $model = User::class;

    protected static ?string $modelLabel = '会员';

    protected static ?string $pluralModelLabel = '会员列表';

    protected static string|\UnitEnum|null $navigationGroup = '会员与账务';

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('id')->label('会员编号')->searchable(),
            TextColumn::make('name')->label('会员名')->searchable(),
            TextColumn::make('phone')->label('手机号')->searchable(),
            TextColumn::make('telegram')->label('Telegram')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('whatsapp')->label('WhatsApp')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('inviter_id')->label('邀请人编号')->placeholder('—'),
            TextColumn::make('balance_cents')->label('当前余额')->money('USD', divideBy: 100),
            TextColumn::make('invite_code')->label('邀请码'),
            TextColumn::make('created_at')->label('注册时间')->dateTime(timezone: 'Asia/Singapore')->sortable(),
        ])->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => ListMembers::route('/')];
    }
}

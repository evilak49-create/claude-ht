<?php

namespace App\Filament;

use App\Services\BusinessCalendar;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

final class AdminDateFilter
{
    public static function configure(Table $table): Table
    {
        return $table->filtersLayout(FiltersLayout::Dropdown)
            ->filtersTriggerAction(fn (Action $action): Action => $action->button()->label('筛选'));
    }

    public static function make(string $name = 'record_date', string $label = '创建日期', string $column = 'created_at'): Filter
    {
        return Filter::make($name)
            ->label($label.'（UTC+8）')
            ->schema([
                DatePicker::make('from')->label('开始日期'),
                DatePicker::make('until')->label('结束日期')->afterOrEqual('from'),
            ])
            ->query(fn (Builder $query, array $data) => self::apply($query, $query->qualifyColumn($column), $data))
            ->indicateUsing(function (array $data) use ($label): array {
                $indicators = [];

                if (filled($data['from'] ?? null)) {
                    $indicators[] = Indicator::make($label.'从 '.$data['from'])->removeField('from');
                }

                if (filled($data['until'] ?? null)) {
                    $indicators[] = Indicator::make($label.'至 '.$data['until'])->removeField('until');
                }

                return $indicators;
            });
    }

    public static function apply(Builder|QueryBuilder $query, string $column, array $data): Builder|QueryBuilder
    {
        return $query
            ->when($data['from'] ?? null, fn ($query, string $date) => $query->where($column, '>=', BusinessCalendar::dayStart($date)))
            ->when($data['until'] ?? null, fn ($query, string $date) => $query->where($column, '<', BusinessCalendar::dayStart($date)->addDay()));
    }
}

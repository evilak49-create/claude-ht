<?php

namespace App\Filament;

use Filament\Resources\Resource;
use Filament\Tables\Table;

abstract class AdminResource extends Resource
{
    protected static string $recordSortColumn = 'created_at';

    protected static ?string $recordDateColumn = 'created_at';

    protected static string $recordDateFilter = 'record_date';

    protected static string $recordDateLabel = '创建日期';

    public static function configureTable(Table $table): void
    {
        parent::configureTable($table);

        $table->defaultSort(static::$recordSortColumn, 'desc');
        AdminDateFilter::configure($table);

        if (static::$recordDateColumn !== null) {
            $table->pushFilters([AdminDateFilter::make(
                static::$recordDateFilter,
                static::$recordDateLabel,
                static::$recordDateColumn,
            )]);
        }
    }
}

<?php

namespace App\Filament\Resources;

use App\Filament\AdminResource;
use App\Filament\AdminStatus;
use App\Filament\Resources\LanguageEntryResource\Pages\ListLanguageEntries;
use App\Filament\Resources\LanguageEntryResource\Pages\EditLanguageEntry;
use App\Models\Administrator;
use App\Models\ContentLanguage;
use App\Models\ContentSource;
use App\Services\ContentCatalog;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class LanguageEntryResource extends AdminResource
{
    protected static ?string $model = ContentSource::class;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $modelLabel = '语言文案';

    protected static ?string $pluralModelLabel = '语言文案';

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof Administrator && $user->allows('content.manage');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('key', 'like', 'pack.%')->where('key', 'not like', 'pack.invest%');
    }

    public static function table(Table $table): Table
    {
        return $table->modifyQueryUsing(fn (Builder $query, ListLanguageEntries $livewire) => $query->addSelect([
            'pack_sync_status' => DB::table('content_translations')->select('status')
                ->whereColumn('content_key', 'content_sources.key')->whereColumn('source_version', 'content_sources.version')
                ->where('language_code', $livewire->languageCode()),
        ]))->columns([
            TextColumn::make('key')->label('文案位置')->searchable()->formatStateUsing(fn (string $state): string => substr($state, 5)),
            TextColumn::make('source_text')->label('简体中文')->searchable()->wrap(),
            TextColumn::make('translation')->label('译文')->wrap()->placeholder('—')
                ->state(fn (ContentSource $record, ListLanguageEntries $livewire): ?string => $livewire->translation($record->key))
                ->searchable(query: fn (Builder $query, string $search, ListLanguageEntries $livewire): Builder =>
                    $query->whereIn('key', $livewire->translationKeys($search))),
            TextColumn::make('status')->label('翻译状态')->badge()
                ->state(fn (ContentSource $record, ListLanguageEntries $livewire): string => match (true) {
                    $livewire->languageCode() === ($record->pack_source_locale ?? ContentCatalog::DEFAULT_LANGUAGE) => '源文案',
                    $record->pack_source_locale !== null && $record->pack_sync_status === 'failed' => '翻译失败',
                    $record->pack_source_locale !== null && $record->pack_sync_status !== 'translated' => '待同步',
                    $livewire->translation($record->key) === null => '回退中文',
                    default => '已翻译',
                })
                ->color(AdminStatus::color(...)),
        ])
            ->filters([
                SelectFilter::make('language')->label('语言')->options(fn () => ContentLanguage::orderBy('sort_order')->pluck('label', 'code'))
                    ->default('en')->query(fn (Builder $query): Builder => $query),
                SelectFilter::make('module')->label('模块')->options(fn () => self::getEloquentQuery()->pluck('key')
                    ->map(fn (string $key): string => explode('.', $key)[1])->unique()->sort()->mapWithKeys(fn (string $key) => [$key => $key]))
                    ->query(fn (Builder $query, array $data): Builder => $query->when($data['value'] ?? null,
                        fn (Builder $query, string $module) => $query->where(fn (Builder $query) => $query
                            ->where('key', 'pack.'.$module)->orWhere('key', 'like', 'pack.'.$module.'.%')))),
                SelectFilter::make('status')->label('翻译状态')->options(['translated' => '已翻译', 'fallback' => '回退中文'])
                    ->query(fn (Builder $query, array $data, ListLanguageEntries $livewire): Builder => match ($data['value'] ?? null) {
                        'translated' => $query->whereIn('key', $livewire->translationKeys()),
                        'fallback' => $query->whereNotIn('key', $livewire->translationKeys()),
                        default => $query,
                    }),
            ])->recordActions([
                EditAction::make()->url(fn (ContentSource $record, ListLanguageEntries $livewire) => static::getUrl('edit', [
                    'record' => $record, 'language' => $livewire->languageCode(),
                ])),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListLanguageEntries::route('/'), 'edit' => EditLanguageEntry::route('/{record}/edit')];
    }
}

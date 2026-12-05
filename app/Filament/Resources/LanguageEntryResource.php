<?php

namespace App\Filament\Resources;

use App\Filament\Resources\LanguageEntryResource\Pages\ListLanguageEntries;
use App\Models\Administrator;
use App\Models\ContentLanguage;
use App\Models\ContentSource;
use App\Services\ContentCatalog;
use App\Services\FrontendCopy;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class LanguageEntryResource extends Resource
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
        return $table->columns([
            TextColumn::make('key')->label('文案位置')->searchable()->formatStateUsing(fn (string $state): string => substr($state, 5)),
            TextColumn::make('source_text')->label('简体中文')->searchable()->wrap(),
            TextColumn::make('translation')->label('译文')->wrap()->placeholder('—')
                ->state(fn (ContentSource $record, ListLanguageEntries $livewire): ?string => $livewire->translation($record->key))
                ->searchable(query: fn (Builder $query, string $search, ListLanguageEntries $livewire): Builder =>
                    $query->whereIn('key', $livewire->translationKeys($search))),
            TextColumn::make('status')->label('翻译状态')->badge()
                ->state(fn (ContentSource $record, ListLanguageEntries $livewire): string => $livewire->languageCode() === ContentCatalog::DEFAULT_LANGUAGE
                    ? '源文案' : ($livewire->translation($record->key) === null ? '回退中文' : '已翻译')),
        ])->defaultSort('key')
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
                EditAction::make()->schema(fn (ListLanguageEntries $livewire): array => [
                    Textarea::make('source_text')->label('简体中文')->required()->rows(4)->maxLength(12000),
                    Textarea::make('translation')->label('译文')->rows(4)->maxLength(12000)
                        ->visible($livewire->languageCode() !== ContentCatalog::DEFAULT_LANGUAGE),
                ])->fillForm(fn (ContentSource $record, ListLanguageEntries $livewire): array => [
                    'source_text' => $record->source_text,
                    'translation' => $livewire->translation($record->key),
                ])->using(function (ContentSource $record, array $data, ListLanguageEntries $livewire): ContentSource {
                    $language = $livewire->languageCode();
                    $translation = $data['translation'] ?? '';
                    if (filled($translation) && ! FrontendCopy::preservesPlaceholders($data['source_text'], $translation)) {
                        $path = $livewire->getSchema($livewire->getMountedActionSchemaName())->getStatePath();
                        throw ValidationException::withMessages(["{$path}.translation" => '译文必须保留简体中文中的占位符。']);
                    }
                    if (! FrontendCopy::preservesPlaceholders($record->source_text, $data['source_text'])) {
                        $path = $livewire->getSchema($livewire->getMountedActionSchemaName())->getStatePath();
                        throw ValidationException::withMessages(["{$path}.source_text" => '请保留简体中文文案中的占位符。']);
                    }
                    $saved = app(FrontendCopy::class)->save($record, $data['source_text'],
                        $language === ContentCatalog::DEFAULT_LANGUAGE ? [] : [$language => $translation]);
                    $livewire->clearPack();

                    return $saved;
                }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListLanguageEntries::route('/')];
    }
}

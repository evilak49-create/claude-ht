<?php

namespace App\Filament\Resources;

use App\Filament\AdminResource;
use App\Filament\Resources\ContentLanguageResource\Pages\ManageContentLanguages;
use App\Jobs\QueueLanguageTranslations;
use App\Models\ContentLanguage;
use App\Services\ContentAi;
use App\Services\ContentCatalog;
use App\Services\FrontendCopy;
use Filament\Actions\EditAction;
use Filament\Actions\Action;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use UnitEnum;

class ContentLanguageResource extends AdminResource
{
    protected static ?string $model = ContentLanguage::class;

    protected static string|UnitEnum|null $navigationGroup = '内容管理';

    protected static ?string $modelLabel = '语言包';

    protected static ?string $pluralModelLabel = '语言包';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('code')->label('语言代码')->required()->maxLength(16)->unique()
                ->regex('/^[a-z]{2,3}(-[A-Z]{2})?$/D')->notIn(['zh'])->disabledOn('edit'),
            TextInput::make('label')->label('语言名称')->required()->maxLength(64),
            TextInput::make('sort_order')->label('排序')->required()->integer()->minValue(0)->default(0),
            Toggle::make('enabled')->label('启用')->default(true)
                ->disabled(fn (?ContentLanguage $record) => $record?->code === ContentCatalog::DEFAULT_LANGUAGE),
            Section::make('界面文案')->schema([
                KeyValue::make('pack')->hiddenLabel()->keyLabel('语言键')->valueLabel('界面文案')->columnSpanFull(),
            ])->description('启用语言后，系统会根据中文补译缺少的文案。')
                ->collapsible()->collapsed(fn (?ContentLanguage $record) => $record?->code !== ContentCatalog::DEFAULT_LANGUAGE)
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('code')->label('代码')->searchable(),
                TextColumn::make('label')->label('语言名称')->searchable(),
                IconColumn::make('enabled')->label('启用')->boolean(),
                TextColumn::make('pack_version')->label('版本'),
                TextColumn::make('progress')->label('翻译进度')
                    ->state(function (ContentLanguage $record): string {
                        $source = ContentLanguage::find(ContentCatalog::DEFAULT_LANGUAGE)?->pack ?? [];

                        return count(array_intersect_key($record->pack, $source)).' / '.count($source);
                    }),
                TextColumn::make('sort_order')->label('排序')->sortable(),
                TextColumn::make('updated_at')->label('更新时间')->dateTime(timezone: 'Asia/Singapore')->sortable(),
            ])
            ->recordActions([
                Action::make('entries')->label('管理文案')->url(fn (ContentLanguage $record): string =>
                    LanguageEntryResource::getUrl('index', ['tableFilters' => ['language' => ['value' => $record->code]]])),
                EditAction::make()->using(fn (ContentLanguage $record, array $data, ManageContentLanguages $livewire) => self::save($data, $livewire, $record)),
            ]);
    }

    public static function save(array $data, ManageContentLanguages $livewire, ?ContentLanguage $record = null): ContentLanguage
    {
        return DB::transaction(function () use ($data, $livewire, $record) {
            $language = $record === null ? new ContentLanguage : ContentLanguage::query()->lockForUpdate()->findOrFail($record->code);
            $version = $language->pack_version;
            $previousPack = $language->pack ?? [];
            $data['pack'] = Arr::dot($data['pack'] ?? $previousPack);
            $source = $language->code === ContentCatalog::DEFAULT_LANGUAGE
                ? ($language->pack ?? [])
                : (ContentLanguage::find(ContentCatalog::DEFAULT_LANGUAGE)?->pack ?? []);
            foreach ($data['pack'] as $key => $value) {
                if (preg_match('/^[A-Za-z][A-Za-z0-9_.-]{0,119}$/D', (string) $key) !== 1 || ! is_string($value) || trim($value) === '' ||
                    (isset($source[$key]) && ! FrontendCopy::preservesPlaceholders($source[$key], $value))) {
                    $path = $livewire->getSchema($livewire->getMountedActionSchemaName())->getStatePath();
                    throw ValidationException::withMessages(["{$path}.pack" => '请填写有效的语言键和文案，并保留占位符。']);
                }
            }

            $language->fill($data);
            if ($language->code === ContentCatalog::DEFAULT_LANGUAGE) {
                $language->enabled = true;
            }
            $language->pack_version = $version === null ? 1 : $version + (int) $language->isDirty('pack');
            $sourceChanged = $language->code === ContentCatalog::DEFAULT_LANGUAGE && $language->isDirty('pack');
            $language->save();
            if ($sourceChanged) {
                ContentLanguage::whereKeyNot($language->code)->increment('pack_version');
            }
            app(FrontendCopy::class)->syncPackIndex($language, $previousPack);
            if ($language->enabled && $language->code !== ContentCatalog::DEFAULT_LANGUAGE && app(ContentAi::class)->configured()) {
                QueueLanguageTranslations::dispatch($language->code)->afterCommit();
            }

            return $language;
        }, 3);
    }

    public static function getPages(): array
    {
        return ['index' => ManageContentLanguages::route('/')];
    }
}

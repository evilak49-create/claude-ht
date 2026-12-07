<?php

namespace App\Filament\Resources;

use App\Filament\AdminResource;
use App\Filament\Resources\ContentLanguageResource\Pages\ManageContentLanguages;
use App\Jobs\QueueLanguageTranslations;
use App\Models\ContentLanguage;
use App\Services\ContentAi;
use App\Services\ContentCatalog;
use Filament\Actions\EditAction;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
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
                Action::make('entries')->label('管理界面文案')->url(fn (ContentLanguage $record): string =>
                    LanguageEntryResource::getUrl('index', ['filters' => ['language' => ['value' => $record->code]]])),
                EditAction::make()->using(fn (ContentLanguage $record, array $data) => self::save($data, $record)),
            ]);
    }

    public static function save(array $data, ?ContentLanguage $record = null): ContentLanguage
    {
        return DB::transaction(function () use ($data, $record) {
            $language = $record === null ? new ContentLanguage : ContentLanguage::query()->lockForUpdate()->findOrFail($record->code);
            if ($record === null) {
                $language->fill(['code' => $data['code'], 'pack' => [], 'pack_version' => 1]);
            }

            $language->fill(array_intersect_key($data, array_flip(['label', 'sort_order', 'enabled'])));
            if ($language->code === ContentCatalog::DEFAULT_LANGUAGE) {
                $language->enabled = true;
            }
            $language->save();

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

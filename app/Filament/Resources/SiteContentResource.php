<?php

namespace App\Filament\Resources;

use App\Filament\AdminResource;
use App\Filament\Resources\SiteContentResource\Pages\EditSiteContent;
use App\Filament\Resources\SiteContentResource\Pages\ManageSiteContent;
use App\Models\ContentLanguage;
use App\Models\ContentSource;
use App\Models\HelpArticle;
use App\Services\ContentCatalog;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class SiteContentResource extends AdminResource
{
    private const LABELS = [
        'home.tagline' => '首页一句话介绍',
        'rental.terms' => '全站租赁条款',
        'about.body' => '关于我们',
        'help.payout_slug' => '收款地址帮助文章',
    ];

    protected static ?string $model = ContentSource::class;

    protected static string|UnitEnum|null $navigationGroup = '内容管理';

    protected static ?string $modelLabel = '文案管理';

    protected static ?string $pluralModelLabel = '文案管理';

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereKey(array_keys(self::LABELS));
    }

    public static function canEdit(Model $record): bool
    {
        return isset(self::LABELS[$record->getKey()]) && parent::canEdit($record);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components(function (ContentSource $record): array {
            $key = $record->key;
            if ($key === 'help.payout_slug') {
                return [Select::make('source_text')->label(self::LABELS[$key])->required()
                    ->options(fn () => HelpArticle::query()->where('published', true)
                        ->where('type', HelpArticle::HELP_CENTER)->orderBy('sort_order')->pluck('title', 'slug'))];
            }
            $source = self::editor('source_text', $key)->label(self::LABELS[$key])->required($key !== 'home.tagline');
            if ($key === 'home.tagline') {
                $source->helperText('留空时显示「按月签约，按天结算租金」。');
            }

            $translations = app(ContentCatalog::class)->languages()
                ->reject(fn (ContentLanguage $language) => $language->code === ContentCatalog::DEFAULT_LANGUAGE)
                ->map(fn (ContentLanguage $language) => self::editor('translations.'.$language->code, $key)
                    ->label($language->label));

            return [$source, Section::make('人工校对（可选）')
                ->description('保存中文后，系统会为已启用的语言安排自动翻译。')
                ->schema($translations->all())->collapsible()->collapsed()->columnSpanFull()];
        });
    }

    private static function editor(string $name, string $key): Field
    {
        if ($key === 'home.tagline') {
            return TextInput::make($name)->maxLength($name === 'source_text' ? 255 : 12000);
        }

        return RichEditor::make($name)->maxLength(12000)->columnSpanFull()
            ->formatStateUsing(fn (?string $state): ?string => filled($state) ? HelpArticle::bodyHtml($state) : null)
            ->dehydrateStateUsing(fn (?string $state): ?string => filled($state) ? HelpArticle::bodyForStorage($state) : null)
            ->toolbarButtons([['bold', 'italic', 'link'], ['h2', 'h3', 'bulletList', 'orderedList'], ['undo', 'redo']]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('key')->label('文案位置 / 键')->searchable()
                    ->formatStateUsing(fn (string $state) => self::LABELS[$state] ?? $state),
                TextColumn::make('source_text')->label('简体中文 / 当前值')->searchable()->wrap()->limit(100)
                    ->formatStateUsing(fn (string $state): string => HelpArticle::displayBody($state)['text']),
                TextColumn::make('updated_at')->label('更新时间')->dateTime()->sortable(),
            ])
            ->recordActions([
                EditAction::make()->url(fn (ContentSource $record) => static::getUrl('edit', ['record' => $record])),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageSiteContent::route('/'), 'edit' => EditSiteContent::route('/{record}/edit')];
    }
}

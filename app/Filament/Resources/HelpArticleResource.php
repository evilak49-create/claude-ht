<?php

namespace App\Filament\Resources;

use App\Filament\Resources\HelpArticleResource\Pages\ManageHelpArticles;
use App\Models\ContentSource;
use App\Models\HelpArticle;
use App\Services\ContentCatalog;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use UnitEnum;

class HelpArticleResource extends Resource
{
    protected static ?string $model = HelpArticle::class;

    protected static string|UnitEnum|null $navigationGroup = '内容管理';

    protected static ?string $modelLabel = '文章';

    protected static ?string $pluralModelLabel = '文章中心';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('type')->label('文章类型')->options(HelpArticle::TYPES)
                ->default(HelpArticle::HELP_CENTER)->required(),
            TextInput::make('slug')->label('文章地址标识')->required()->unique()->maxLength(100)
                ->regex('/^[a-z0-9]+(-[a-z0-9]+)*$/D')->disabledOn('edit'),
            TextInput::make('sort_order')->label('排序')->required()->integer()->minValue(0)->default(0),
            TextInput::make('title')->label('简体中文标题')->required()->maxLength(255)->columnSpanFull(),
            Textarea::make('body')->label('简体中文正文')->required()->maxLength(6000)->rows(10)->columnSpanFull(),
            Toggle::make('published')->label('发布')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')->label('简体中文标题')->searchable(),
                TextColumn::make('type')->label('文章类型')->badge()
                    ->formatStateUsing(fn (string $state): string => HelpArticle::TYPES[$state] ?? $state),
                TextColumn::make('slug')->label('文章地址标识'),
                TextColumn::make('sort_order')->label('排序')->sortable(),
                IconColumn::make('published')->label('已发布')->boolean(),
            ])
            ->defaultSort('sort_order')
            ->filters([SelectFilter::make('type')->label('文章类型')->options(HelpArticle::TYPES)])
            ->recordActions([
                EditAction::make()->using(fn (HelpArticle $record, array $data, ManageHelpArticles $livewire) => self::save($data, $livewire, $record)),
            ]);
    }

    public static function save(array $data, ManageHelpArticles $livewire, ?HelpArticle $record = null): HelpArticle
    {
        return DB::transaction(function () use ($data, $livewire, $record) {
            $payoutArticle = ContentSource::query()->lockForUpdate()->findOrFail('help.payout_slug');
            $article = $record === null ? new HelpArticle : HelpArticle::query()->lockForUpdate()->findOrFail($record->id);
            $article->fill($data);
            if ($payoutArticle->source_text === $article->slug && (! $article->published || $article->type !== HelpArticle::HELP_CENTER)) {
                $path = $livewire->getSchema($livewire->getMountedActionSchemaName())->getStatePath();
                $field = $article->published ? 'type' : 'published';
                throw ValidationException::withMessages(["{$path}.{$field}" => '请先在文案管理中更换收款地址帮助文章。']);
            }
            $article->save();

            $catalog = app(ContentCatalog::class);
            $catalog->publish($article->contentKey('title'), $article->title);
            $catalog->publish($article->contentKey('body'), $article->body);

            return $article;
        }, 3);
    }

    public static function getPages(): array
    {
        return ['index' => ManageHelpArticles::route('/')];
    }
}

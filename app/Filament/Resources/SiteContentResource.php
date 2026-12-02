<?php

namespace App\Filament\Resources;

use App\Filament\Resources\SiteContentResource\Pages\ManageSiteContent;
use App\Models\ContentSource;
use App\Models\HelpArticle;
use App\Services\ContentCatalog;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use UnitEnum;

class SiteContentResource extends Resource
{
    private const LABELS = [
        'home.tagline' => '首页一句话介绍',
        'rental.terms' => '全站租赁条款',
        'about.body' => '关于我们',
        'support.name' => '客服名称',
        'support.greeting' => '客服欢迎语',
        'support.avatar_url' => '客服头像',
        'help.payout_slug' => '收款地址帮助文章',
    ];

    protected static ?string $model = ContentSource::class;

    protected static string|UnitEnum|null $navigationGroup = '内容与客服';

    protected static ?string $modelLabel = '站点文案';

    protected static ?string $pluralModelLabel = '站点文案';

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereKey(array_keys(self::LABELS));
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components(fn (ContentSource $record) => match ($record->key) {
            'help.payout_slug' => [Select::make('source_text')->label(self::LABELS[$record->key])->required()
                ->options(fn () => HelpArticle::query()->where('published', true)->orderBy('sort_order')->pluck('title', 'slug'))],
            'support.avatar_url' => [TextInput::make('source_text')->label(self::LABELS[$record->key])->required()->maxLength(2048)
                ->regex('~^(https://[^\s]+|/(?!/)[^\s]+)$~D')->helperText('填写 HTTPS 图片地址或以 / 开头的站内图片路径。')],
            'home.tagline', 'support.name' => [TextInput::make('source_text')->label(self::LABELS[$record->key])->maxLength(255)
                ->required($record->key !== 'home.tagline')
                ->helperText($record->key === 'home.tagline' ? '留空时显示「按月签约，按天结算租金」。' : null)],
            default => [Textarea::make('source_text')->label(self::LABELS[$record->key])->required()->maxLength(12000)->rows(12)->columnSpanFull()],
        });
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('key')->label('配置项')->formatStateUsing(fn (string $state) => self::LABELS[$state]),
                TextColumn::make('source_text')->label('当前值')->limit(90),
                TextColumn::make('version')->label('版本'),
                TextColumn::make('updated_at')->label('更新时间')->dateTime(),
            ])
            ->recordActions([
                EditAction::make()->using(fn (ContentSource $record, array $data, ManageSiteContent $livewire) => self::save($record, $data['source_text'] ?? null, $livewire)),
            ]);
    }

    private static function save(ContentSource $record, ?string $text, ManageSiteContent $livewire): ContentSource
    {
        return DB::transaction(function () use ($record, $text, $livewire) {
            if ($record->key === 'help.payout_slug') {
                ContentSource::query()->lockForUpdate()->findOrFail($record->key);
                if (! HelpArticle::query()->where('slug', $text)->where('published', true)->exists()) {
                    $path = $livewire->getSchema($livewire->getMountedActionSchemaName())->getStatePath();
                    throw ValidationException::withMessages(["{$path}.source_text" => '请选择已发布的帮助文章。']);
                }
            }

            return app(ContentCatalog::class)->publish($record->key, $text);
        }, 3);
    }

    public static function getPages(): array
    {
        return ['index' => ManageSiteContent::route('/')];
    }
}

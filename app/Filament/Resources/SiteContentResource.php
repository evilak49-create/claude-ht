<?php

namespace App\Filament\Resources;

use App\Filament\Forms\PublicImageUpload;
use App\Filament\Resources\SiteContentResource\Pages\ManageSiteContent;
use App\Models\ContentLanguage;
use App\Models\ContentSource;
use App\Models\HelpArticle;
use App\Services\ContentCatalog;
use App\Services\FrontendCopy;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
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

    private const GROUPS = [
        'site' => '站点与客服',
        'pack.' => '界面文案',
        'help.' => '帮助文章',
        'rental_projects.' => '出租项目',
    ];

    protected static ?string $model = ContentSource::class;

    protected static string|UnitEnum|null $navigationGroup = '内容管理';

    protected static ?string $modelLabel = '文案管理';

    protected static ?string $pluralModelLabel = '文案管理';

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('key', 'not like', 'pack.invest%')->where('key', 'not like', 'help.investment.%')->where(function (Builder $query): void {
            $query->whereIn('key', array_keys(self::LABELS));
            foreach (array_keys(self::GROUPS) as $group) {
                if ($group !== 'site') {
                    $query->orWhere('key', 'like', $group.'%');
                }
            }
        });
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
            if ($key === 'support.avatar_url') {
                return [PublicImageUpload::make('source_text')->label(self::LABELS[$key])->directory('images/support')->required()];
            }

            $limit = match (true) {
                str_contains($key, '.fields.') && str_starts_with($key, 'rental_projects.') => 100,
                str_ends_with($key, '.name'), str_ends_with($key, '.title'), $key === 'home.tagline' => 255,
                str_starts_with($key, 'help.') => 6000,
                default => 12000,
            };
            $label = self::LABELS[$key] ?? '简体中文';
            $source = in_array($key, ['home.tagline', 'support.name'], true)
                ? TextInput::make('source_text')->helperText($key === 'home.tagline' ? '留空时显示「按月签约，按天结算租金」。' : null)
                : Textarea::make('source_text')->rows(3);
            $source->label($label)->required($key !== 'home.tagline')->maxLength($limit);

            $translations = app(ContentCatalog::class)->languages()
                ->reject(fn (ContentLanguage $language) => $language->code === ContentCatalog::DEFAULT_LANGUAGE)
                ->map(fn (ContentLanguage $language) => Textarea::make('translations.'.$language->code)
                    ->label($language->label)->rows(3)->maxLength(12000));

            return [$source, ...$translations];
        });
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('key')->label('文案位置 / 键')->searchable()
                    ->formatStateUsing(fn (string $state) => self::LABELS[$state] ?? $state),
                TextColumn::make('source_text')->label('简体中文 / 当前值')->searchable()->wrap()->limit(100),
                TextColumn::make('updated_at')->label('更新时间')->dateTime()->sortable(),
            ])
            ->filters([
                SelectFilter::make('group')->label('文案范围')->options(self::GROUPS)
                    ->query(function (Builder $query, array $data): Builder {
                        $group = $data['value'] ?? '';

                        return match (true) {
                            $group === 'site' => $query->whereIn('key', array_keys(self::LABELS)),
                            isset(self::GROUPS[$group]) => $query->where('key', 'like', $group.'%'),
                            default => $query,
                        };
                    }),
            ])
            ->defaultSort('key')
            ->recordActions([
                EditAction::make()
                    ->mutateRecordDataUsing(fn (array $data, ContentSource $record) => $data + [
                        'translations' => in_array($record->key, ContentCatalog::SETTINGS, true) ? [] : app(FrontendCopy::class)->values($record),
                    ])
                    ->using(fn (ContentSource $record, array $data, ManageSiteContent $livewire) => self::save($record, $data, $livewire)),
            ]);
    }

    private static function save(ContentSource $record, array $data, ManageSiteContent $livewire): ContentSource
    {
        $text = $data['source_text'] ?? null;
        $translations = $data['translations'] ?? [];

        return DB::transaction(function () use ($record, $text, $translations, $livewire) {
            if ($record->key === 'help.payout_slug') {
                ContentSource::query()->lockForUpdate()->findOrFail($record->key);
                if (! HelpArticle::query()->where('slug', $text)->where('published', true)->where('type', HelpArticle::HELP_CENTER)->exists()) {
                    $path = $livewire->getSchema($livewire->getMountedActionSchemaName())->getStatePath();
                    throw ValidationException::withMessages(["{$path}.source_text" => '请选择已发布的帮助文章。']);
                }
            }

            try {
                return app(FrontendCopy::class)->save($record, $text, $translations);
            } catch (ValidationException $exception) {
                $path = $livewire->getSchema($livewire->getMountedActionSchemaName())->getStatePath();
                $errors = [];
                foreach ($exception->errors() as $field => $messages) {
                    $errors["{$path}.{$field}"] = $messages;
                }

                throw ValidationException::withMessages($errors);
            }
        }, 3);
    }

    public static function getPages(): array
    {
        return ['index' => ManageSiteContent::route('/')];
    }
}

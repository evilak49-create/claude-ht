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
    public const COST_DIALOG_KEY = 'pack.rental.accountCostTitle';

    public const COST_DIALOG_FIELDS = [
        'accountCostTitle' => '标题',
        'accountCostReferenceSubtitle' => '自行出租副标题',
        'accountCostReferenceExplanation' => '自行出租成本说明',
        'accountCostShopSubtitle' => '商城购入副标题',
        'accountCostShopPaid' => '商城购入已支付说明',
        'accountCostFeeNotice' => '提交费用说明',
        'accountCostFeePolicy' => '费用说明中的强调语',
        'accountCostAcknowledge' => '确认按钮',
    ];

    private const LABELS = [
        'home.tagline' => '首页一句话介绍',
        'help.payout_slug' => '收款地址帮助文章',
        self::COST_DIALOG_KEY => '账号成本提示框',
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
            if ($key === self::COST_DIALOG_KEY) {
                return self::costDialogForm();
            }
            if ($key === 'help.payout_slug') {
                return [Select::make('source_text')->label(self::LABELS[$key])->required()
                    ->options(fn () => HelpArticle::query()->where('published', true)
                        ->where('type', HelpArticle::HELP_CENTER)->orderBy('sort_order')->pluck('title', 'slug'))];
            }
            $source = self::editor('source_text')->label(self::LABELS[$key])->required($key !== 'home.tagline');
            if ($key === 'home.tagline') {
                $source->helperText('留空时显示「按月签约，按天结算租金」。');

            }

            $translations = app(ContentCatalog::class)->languages()
                ->reject(fn (ContentLanguage $language) => $language->code === ContentCatalog::DEFAULT_LANGUAGE)
                ->map(fn (ContentLanguage $language) => self::editor('translations.'.$language->code)
                    ->label($language->label));

            return [$source, Section::make('人工校对（可选）')
                ->description('保存中文后，系统会为已启用的语言安排自动翻译。')
                ->schema($translations->all())->collapsible()->collapsed()->columnSpanFull()];
        });
    }

    public static function costDialogSourceKey(string $field): string
    {
        return 'pack.rental.'.$field;
    }

    private static function costDialogForm(): array
    {
        $translations = app(ContentCatalog::class)->languages()
            ->reject(fn (ContentLanguage $language) => $language->code === ContentCatalog::DEFAULT_LANGUAGE)
            ->map(fn (ContentLanguage $language) => Section::make($language->label)
                ->schema(self::costDialogInputs($language->code))->columns(2)->collapsible()->collapsed());

        return [
            Section::make('简体中文')->schema(self::costDialogInputs())->columns(2)->columnSpanFull(),
            Section::make('人工校对（可选）')->schema($translations->all())->collapsible()->collapsed()->columnSpanFull(),
        ];
    }

    private static function costDialogInputs(?string $language = null): array
    {
        $fields = [];
        foreach (self::COST_DIALOG_FIELDS as $field => $label) {
            $name = 'cost_dialog.'.$field.'.'.($language === null ? 'source_text' : 'translations.'.$language);
            $input = TextInput::make($name)->label($label)->maxLength($language === null ? 255 : 12000)
                ->required($language === null);
            $help = match ($field) {
                'accountCostShopPaid' => '请保留 {price}，前台会替换为实际购买价。',
                'accountCostFeeNotice' => '请保留 {policy}，前台会在此处显示加粗的费用说明。',
                default => null,
            };
            $fields[] = $input->helperText($help);
        }

        return $fields;
    }

    private static function editor(string $name): Field
    {
        return TextInput::make($name)->maxLength($name === 'source_text' ? 255 : 12000);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('key')->label('文案位置 / 键')
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        $matches = array_keys(array_filter(self::LABELS, fn (string $label): bool => str_contains($label, $search)));
                        return $query->where(fn (Builder $keys) => $keys->where('key', 'like', '%'.$search.'%')->orWhereIn('key', $matches));
                    })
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

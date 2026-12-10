<?php

namespace App\Filament\Resources;

use App\Filament\AdminResource;
use App\Filament\AdminStatus;
use App\Filament\Resources\HelpArticleResource\Pages\CreateHelpArticle;
use App\Filament\Resources\HelpArticleResource\Pages\EditHelpArticle;
use App\Filament\Resources\HelpArticleResource\Pages\ManageHelpArticles;
use App\Models\ContentLanguage;
use App\Models\ContentSource;
use App\Models\HelpArticle;
use App\Models\RentalProject;
use App\Services\ContentCatalog;
use App\Services\FrontendCopy;
use App\Services\PublicAssets;
use Filament\Actions\EditAction;
use Filament\Actions\Action;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use UnitEnum;

class HelpArticleResource extends AdminResource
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
            TextInput::make('sort_order')->label('排序')->required()->integer()->minValue(0)->default(0),
            TextInput::make('title')->label('简体中文标题')->required()->maxLength(255)->columnSpanFull(),
            RichEditor::make('body')->label(fn (?HelpArticle $record): string =>
                $record?->slug === HelpArticle::ACCOUNT_COST_SLUG ? '自行出租正文' : '简体中文正文')->required()->maxLength(12000)->columnSpanFull()
                ->helperText('保存中文后，系统会为已启用的语言安排自动翻译。')
                ->formatStateUsing(fn (?string $state): ?string => filled($state) ? HelpArticle::bodyHtml($state) : null)
                ->fileAttachmentsDisk('public')->fileAttachmentsDirectory('images/articles')
                ->fileAttachmentsVisibility('public')->fileAttachmentsMaxSize(2048)
                ->saveUploadedFileAttachmentUsing(fn (TemporaryUploadedFile $file): string =>
                    app(PublicAssets::class)->store($file, 'images/articles'))
                ->getFileAttachmentUrlUsing(fn (string $file): string => url($file))
                ->toolbarButtons([['bold', 'italic', 'link'], ['h2', 'h3', 'bulletList', 'orderedList'], ['attachFiles', 'undo', 'redo']]),
            RichEditor::make('shop_body')->label('商城购入正文')->required()->maxLength(12000)->columnSpanFull()
                ->visible(fn (?HelpArticle $record): bool => $record?->slug === HelpArticle::ACCOUNT_COST_SLUG)
                ->helperText('可使用 {price} 显示实际购买价。')
                ->formatStateUsing(fn (?string $state): ?string => filled($state) ? HelpArticle::bodyHtml($state) : null)
                ->toolbarButtons([['bold', 'italic', 'link'], ['h2', 'h3', 'bulletList', 'orderedList'], ['undo', 'redo']]),
            Toggle::make('published')->label('发布')->default(true)->hiddenOn('create'),
            Section::make('人工校对（可选）')->collapsible()->collapsed()->columnSpanFull()
                ->visible(fn (?HelpArticle $record): bool => $record !== null && isset(HelpArticle::SITE_ARTICLES[$record->slug]))
                ->schema(fn (): array => app(ContentCatalog::class)->languages()
                    ->reject(fn (ContentLanguage $language) => $language->code === ContentCatalog::DEFAULT_LANGUAGE)
                    ->map(fn (ContentLanguage $language) => RichEditor::make('translations.'.$language->code)
                        ->label($language->label)->maxLength(12000)->columnSpanFull()
                        ->formatStateUsing(fn (?string $state): ?string => filled($state) ? HelpArticle::bodyHtml($state) : null)
                        ->dehydrateStateUsing(fn (?string $state): ?string => filled($state) ? HelpArticle::bodyForStorage($state) : null)
                        ->toolbarButtons([['bold', 'italic', 'link'], ['h2', 'h3', 'bulletList', 'orderedList'], ['undo', 'redo']]))->all()),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')->label('ID')->sortable(),
                TextColumn::make('title')->label('简体中文标题')->searchable()->wrap(),
                TextColumn::make('type')->label('文章类型')->badge()
                    ->formatStateUsing(fn (string $state): string => HelpArticle::TYPES[$state] ?? $state),
                TextColumn::make('slug')->label('文章地址标识')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('sort_order')->label('排序')->sortable(),
                TextColumn::make('published')->label('状态')->badge()->formatStateUsing(fn ($state) => $state ? '已发布' : '已下架')
                    ->color(fn ($state) => AdminStatus::color($state ? '已发布' : '已下架')),
                TextColumn::make('created_at')->label('创建时间')->dateTime(timezone: 'Asia/Singapore')->sortable(),
                TextColumn::make('updated_at')->label('更新时间')->dateTime(timezone: 'Asia/Singapore')->sortable(),
            ])
            ->filters([
                SelectFilter::make('type')->label('文章类型')->options(HelpArticle::TYPES),
                TernaryFilter::make('published')->label('发布状态')->trueLabel('已发布')->falseLabel('已下架'),
            ])
            ->recordActions([
                Action::make('preview')->label('预览')->modal()->modalHeading(fn (HelpArticle $record): string => $record->title)
                    ->modalContent(fn (HelpArticle $record) => new HtmlString('<div class="prose max-w-none">'.HelpArticle::bodyHtml($record->body).'</div>'))
                    ->modalSubmitAction(false)->modalCancelActionLabel('关闭'),
                EditAction::make(),
                Action::make('unpublish')->label('下架')->color('danger')->requiresConfirmation()
                    ->visible(fn (HelpArticle $record): bool => $record->published)
                    ->action(fn (HelpArticle $record, Action $action) => self::unpublish($record, $action)),
            ]);
    }

    public static function save(array $data, ?HelpArticle $record = null): HelpArticle
    {
        return DB::transaction(function () use ($data, $record) {
            $payoutArticle = ContentSource::query()->lockForUpdate()->findOrFail('help.payout_slug');
            $article = $record === null ? new HelpArticle : HelpArticle::query()->lockForUpdate()->findOrFail($record->id);
            $translations = $data['translations'] ?? [];
            $shopBody = $data['shop_body'] ?? null;
            unset($data['slug'], $data['translations'], $data['shop_body']);
            $data['body'] = HelpArticle::bodyForStorage($data['body']);
            $article->fill($record === null ? ['published' => true] + $data : $data);
            $reference = self::reference($article, $payoutArticle->source_text);
            if ($reference !== null) {
                $field = $article->published ? 'type' : 'published';
                throw ValidationException::withMessages(["data.{$field}" => $reference]);
            }
            $article->save();

            $catalog = app(ContentCatalog::class);
            $catalog->publish($article->contentKey('title'), $article->title, retryMissingTranslations: true);
            $bodyKey = $article->contentKey('body');
            if (isset(HelpArticle::SITE_ARTICLES[$article->slug]) && $translations !== []) {
                try {
                    app(FrontendCopy::class)->save(ContentSource::query()->findOrFail($bodyKey), $article->body, $translations);
                } catch (ValidationException $exception) {
                    throw ValidationException::withMessages(collect($exception->errors())
                        ->mapWithKeys(fn (array $errors, string $field): array => ['data.'.$field => $errors])->all());
                }
            } else {
                $catalog->publish($bodyKey, $article->body, retryMissingTranslations: true);
            }

            if ($article->slug === HelpArticle::ACCOUNT_COST_SLUG && $shopBody !== null) {
                $catalog->publish($article->contentKey('shop_body'), HelpArticle::bodyForStorage($shopBody), retryMissingTranslations: true);
            }

            return $article;
        }, 3);
    }

    private static function unpublish(HelpArticle $record, Action $action): void
    {
        DB::transaction(function () use ($record, $action): void {
            $payoutSlug = ContentSource::query()->lockForUpdate()->findOrFail('help.payout_slug')->source_text;
            $article = HelpArticle::query()->lockForUpdate()->findOrFail($record->id);
            $article->published = false;
            if ($reference = self::reference($article, $payoutSlug)) {
                \Filament\Notifications\Notification::make()->danger()->title('文章仍在使用')->body($reference)->send();
                $action->halt();
            }
            $article->save();
        }, 3);
    }

    private static function reference(HelpArticle $article, string $payoutSlug): ?string
    {
        $siteType = $article->slug === HelpArticle::ACCOUNT_COST_SLUG
            ? HelpArticle::COST_NOTICE
            : (HelpArticle::SITE_ARTICLES[$article->slug]['type'] ?? null);
        if ($siteType !== null && (! $article->published || $article->type !== $siteType)) {
            return '该文章正在站内使用，请保持发布状态和文章类型。';
        }
        if ($payoutSlug === $article->slug && (! $article->published || $article->type !== HelpArticle::HELP_CENTER)) {
            return '请先在文案管理中更换收款地址帮助文章。';
        }
        if ($article->exists && (! $article->published || $article->type !== HelpArticle::REGISTRATION_TUTORIAL)) {
            $projects = RentalProject::query()->where('registration_tutorial_id', $article->id)->orderBy('id')->pluck('name');
            if ($projects->isNotEmpty()) {
                return '请先更换以下出租项目的注册教程：'.$projects->join('、');
            }
        }

        return null;
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageHelpArticles::route('/'),
            'create' => CreateHelpArticle::route('/create'),
            'edit' => EditHelpArticle::route('/{record}/edit'),
        ];
    }
}

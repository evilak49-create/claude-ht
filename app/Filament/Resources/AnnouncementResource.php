<?php

namespace App\Filament\Resources;

use App\Filament\AdminResource;
use App\Filament\AdminStatus;
use App\Filament\Resources\AnnouncementResource\Pages\CreateAnnouncement;
use App\Filament\Resources\AnnouncementResource\Pages\EditAnnouncement;
use App\Filament\Resources\AnnouncementResource\Pages\ManageAnnouncements;
use App\Models\Administrator;
use App\Models\Announcement;
use App\Models\HelpArticle;
use App\Services\ContentCatalog;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;
use UnitEnum;

class AnnouncementResource extends AdminResource
{
    protected static ?string $model = Announcement::class;

    protected static string|UnitEnum|null $navigationGroup = '内容管理';

    protected static ?string $modelLabel = '公告';

    protected static ?string $pluralModelLabel = '公告管理';

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof Administrator && $user->allows('content.manage');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')->label('中文标题')->required()->maxLength(255)->columnSpanFull(),
            RichEditor::make('body')->label('中文正文')->required()->maxLength(12000)->columnSpanFull()
                ->helperText('保存后，系统会为已启用的语言安排自动翻译。')
                ->formatStateUsing(fn (?string $state): ?string => filled($state) ? HelpArticle::bodyHtml($state) : null)
                ->dehydrateStateUsing(fn (string $state): string => HelpArticle::bodyForStorage($state))
                ->toolbarButtons([['bold', 'italic', 'link'], ['h2', 'h3', 'bulletList', 'orderedList'], ['undo', 'redo']]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('id')->label('ID')->sortable(),
            TextColumn::make('title')->label('标题')->searchable()->wrap(),
            TextColumn::make('status')->label('状态')->badge()
                ->state(fn (Announcement $record): string => $record->published_at ? '已发布' : '已下架')
                ->color(AdminStatus::color(...)),
            TextColumn::make('created_at')->label('创建时间')->dateTime(timezone: 'Asia/Singapore')->sortable(),
            TextColumn::make('published_at')->label('发布时间')->dateTime(timezone: 'Asia/Singapore')->sortable(),
            TextColumn::make('updated_at')->label('更新时间')->dateTime(timezone: 'Asia/Singapore')->sortable(),
        ])
            ->filters([TernaryFilter::make('published_at')->label('发布状态')->nullable()
                ->trueLabel('已发布')->falseLabel('已下架')])
            ->recordActions([
                Action::make('preview')->label('预览')->modal()->modalHeading(fn (Announcement $record): string => $record->title)
                    ->modalContent(fn (Announcement $record) => new HtmlString('<div class="prose max-w-none">'.HelpArticle::bodyHtml($record->body).'</div>'))
                    ->modalSubmitAction(false)->modalCancelActionLabel('关闭'),
                EditAction::make(),
                Action::make('unpublish')->label('下架')->color('danger')->requiresConfirmation()
                    ->visible(fn (Announcement $record): bool => $record->published_at !== null)
                    ->action(fn (Announcement $record) => $record->update(['published_at' => null])),
                Action::make('publish')->label('发布')->requiresConfirmation()
                    ->visible(fn (Announcement $record): bool => $record->published_at === null)
                    ->action(function (Announcement $record): void {
                        $record->update(['published_at' => now()]);
                        self::publishCopy($record);
                    }),
            ]);
    }

    public static function publishCopy(Announcement $record): void
    {
        $catalog = app(ContentCatalog::class);
        foreach (['title', 'body'] as $field) {
            $catalog->publish($record->contentKey($field), $record->{$field}, retryMissingTranslations: true);
        }
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageAnnouncements::route('/'),
            'create' => CreateAnnouncement::route('/create'),
            'edit' => EditAnnouncement::route('/{record}/edit'),
        ];
    }
}

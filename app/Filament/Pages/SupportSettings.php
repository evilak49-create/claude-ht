<?php

namespace App\Filament\Pages;

use App\Filament\Forms\PublicImageUpload;
use App\Models\Administrator;
use App\Models\ContentLanguage;
use App\Models\ContentSource;
use App\Services\ContentCatalog;
use App\Services\FrontendCopy;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;
use UnitEnum;

class SupportSettings extends Page
{
    protected static string|UnitEnum|null $navigationGroup = '客服管理';

    protected static ?string $title = '客服设置';

    protected string $view = 'filament.pages.support-settings';

    private const TEXT_FIELDS = [
        'name' => '客服名称',
        'greeting' => '欢迎语',
        'handoff_label' => '人工客服按钮名称',
        'handoff_message' => '转接话术',
    ];

    public ?array $data = [];

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof Administrator && $user->allows('support.settings');
    }

    public function mount(): void
    {
        $copy = app(FrontendCopy::class);
        $data = [];
        foreach (array_keys(self::TEXT_FIELDS) as $key) {
            $record = ContentSource::findOrFail('support.'.$key);
            $data[$key] = $record->source_text;
            $data['translations'][$key] = $copy->values($record);
        }
        foreach (['avatar_url', 'ai_enabled', 'ai_rules', 'handoff_url'] as $key) {
            $data[$key] = ContentSource::findOrFail('support.'.$key)->source_text;
        }
        $data['ai_enabled'] = $data['ai_enabled'] === '1';
        $this->form->fill($data);
    }

    public function form(Schema $schema): Schema
    {
        $languageFields = app(ContentCatalog::class)->languages()
            ->reject(fn (ContentLanguage $language): bool => $language->code === ContentCatalog::DEFAULT_LANGUAGE)
            ->map(fn (ContentLanguage $language): Section => Section::make($language->label)
                ->schema($this->textFields($language->code))->columns(2));

        return $schema->components([
            Section::make('客服资料与转接')->schema([
                PublicImageUpload::make('avatar_url')->label('头像')->directory('images/support'),
                TextInput::make('handoff_url')->label('外部人工客服链接')->url()->rule('url:http,https')->maxLength(2048),
                ...$this->textFields(),
            ])->columns(2),
            Section::make('AI 设置')->schema([
                Toggle::make('ai_enabled')->label('启用 AI 接待')->default(true),
                Textarea::make('ai_rules')->label('AI 回复要求')->maxLength(6000)->rows(4),
            ]),
            ...$languageFields,
        ])->statePath('data');
    }

    private function textFields(?string $language = null): array
    {
        $fields = [];
        foreach (self::TEXT_FIELDS as $key => $label) {
            $field = $language === null ? $key : 'translations.'.$key.'.'.$language;
            $component = in_array($key, ['name', 'handoff_label'], true)
                ? TextInput::make($field)->maxLength(255)
                : Textarea::make($field)->maxLength(3000)->rows(3);
            $fields[] = $component->label($label)->required($language === null);
        }

        return $fields;
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);
        $data = $this->form->getState();
        DB::transaction(function () use ($data): void {
            $catalog = app(ContentCatalog::class);
            $copy = app(FrontendCopy::class);
            foreach (array_keys(self::TEXT_FIELDS) as $key) {
                $copy->save(ContentSource::findOrFail('support.'.$key), $data[$key], $data['translations'][$key] ?? []);
            }
            foreach (['avatar_url', 'ai_rules', 'handoff_url'] as $key) {
                $catalog->publish('support.'.$key, $data[$key] ?? null);
            }
            $catalog->publish('support.ai_enabled', $data['ai_enabled'] ? '1' : '0');
        }, 3);
        Notification::make()->success()->title('客服设置已保存')->send();
    }
}

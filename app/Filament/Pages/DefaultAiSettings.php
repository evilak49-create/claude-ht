<?php

namespace App\Filament\Pages;

use App\Models\ContentSource;
use App\Models\SystemConfiguration;
use App\Services\ContentAi;
use App\Services\ContentCatalog;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Throwable;

class DefaultAiSettings extends SystemSettingsPage
{
    protected static ?string $title = '默认 AI';

    protected static ?int $navigationSort = 30;

    public function mount(ContentAi $ai): void
    {
        $this->form->fill(Arr::except($ai->settings(), ['key']));
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Section::make('服务配置')->description('客服对话和语言包翻译使用此配置。')->schema([
                TextInput::make('provider')->label('服务商')->required()->maxLength(80),
                TextInput::make('endpoint')->label('聊天接口地址')->url()->required()->maxLength(500)
                    ->placeholder('https://api.example.com/v1/chat/completions'),
                TextInput::make('model')->label('模型')->required()->maxLength(120),
                TextInput::make('key')->label('API 密钥')->password()->maxLength(2048)
                    ->helperText('留空时继续使用已保存的密钥。'),
                TextInput::make('timeout')->label('超时（秒）')->integer()->required()->minValue(1)->maxValue(120),
            ])->columns(2),
        ]);
    }

    public function saveLabel(): string
    {
        return '测试并启用';
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);
        $settings = $this->form->getState();
        $ai = app(ContentAi::class);
        $current = $ai->settings();
        if (blank($settings['key'] ?? null) && filled($current['key'] ?? null)) {
            if (strtolower(parse_url($settings['endpoint'], PHP_URL_HOST) ?? '') !== strtolower(parse_url($current['endpoint'] ?? '', PHP_URL_HOST) ?? '')) {
                throw ValidationException::withMessages(['data.key' => '更换服务域名时，请输入该服务的 API 密钥。']);
            }
            $settings['key'] = $current['key'];
        }
        try {
            $ai->test($settings);
        } catch (Throwable) {
            $this->data['key'] = null;
            throw ValidationException::withMessages(['data.endpoint' => '测试失败。请核对服务商地址、模型、密钥及服务权限。']);
        }

        SystemConfiguration::write(ContentAi::CONFIGURATION_KEY, $settings);
        $this->data['key'] = null;
        $catalog = app(ContentCatalog::class);
        $languages = $catalog->languages()->pluck('code');
        foreach (ContentSource::query()->whereKey(['support.name', 'support.greeting', ...ContentCatalog::SUPPORT_COPY])->get() as $source) {
            foreach ($languages as $language) {
                $catalog->queueTranslation($source, $language);
            }
        }
        Notification::make()->success()->title('连接测试通过，默认 AI 已启用')->send();
    }
}

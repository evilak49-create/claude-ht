<?php

namespace App\Filament\Pages;

use App\Models\StorageProfile;
use App\Models\SystemConfiguration;
use App\Services\CloudObjectStorage;
use App\Services\PublicAssets;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class ObjectStorageSettings extends SystemSettingsPage
{
    protected static ?string $title = '对象存储';

    protected static ?int $navigationSort = 20;

    public function mount(): void
    {
        $id = SystemConfiguration::read(PublicAssets::DEFAULT_KEY)['profile_id'] ?? null;
        $provider = $id === null ? 'local' : (StorageProfile::query()->find($id)?->provider ?? 'local');
        $this->fillProvider($provider);
    }

    public function getSubheading(): string
    {
        $id = SystemConfiguration::read(PublicAssets::DEFAULT_KEY)['profile_id'] ?? null;
        $provider = $id === null ? null : StorageProfile::query()->find($id)?->provider;

        return '当前默认存储：'.(CloudObjectStorage::PROVIDERS[$provider] ?? '本地存储');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Select::make('provider')->label('存储服务')->options(['local' => '本地存储', ...CloudObjectStorage::PROVIDERS])
                ->required()->live()->afterStateUpdated(fn (?string $state) => $this->fillProvider($state ?? 'local')),
            Section::make('对象存储配置')->description('上传测试文件后核对读取、访问域名及删除权限。')
                ->visible(fn (Get $get): bool => $get('provider') !== 'local')
                ->schema([
                    TextInput::make('bucket')->label('Bucket')->required()->maxLength(63)
                        ->regex('/\A[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]\z/'),
                    TextInput::make('region')->label('区域')->required()->maxLength(40)->regex('/\A[a-z0-9-]+\z/'),
                    TextInput::make('endpoint')->label('Endpoint')->url()->maxLength(255)
                        ->helperText('留空时使用服务商当前区域的默认 Endpoint。'),
                    TextInput::make('access_url')->label('访问域名')->url()->required()->maxLength(255)
                        ->placeholder('https://assets.example.com'),
                    TextInput::make('access_key')->label('Access Key ID')->password()->maxLength(255)
                        ->helperText('留空时继续使用已保存的凭证。'),
                    TextInput::make('secret')->label('Access Key Secret')->password()->maxLength(1024)
                        ->helperText('留空时继续使用已保存的凭证。'),
                    Toggle::make('activate')->label('测试通过后设为默认')->columnSpanFull(),
                ])->columns(2),
        ]);
    }

    public function saveLabel(): string
    {
        return ($this->data['provider'] ?? null) === 'local' ? '使用本地存储' : '测试并保存';
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);
        $data = $this->form->getState();
        $provider = $data['provider'];
        if ($provider === 'local') {
            SystemConfiguration::write(PublicAssets::DEFAULT_KEY, ['profile_id' => null]);
            Notification::make()->success()->title('本地存储已设为新上传的默认位置')->send();

            return;
        }
        abort_unless(isset(CloudObjectStorage::PROVIDERS[$provider]), 422);

        $previous = $this->latest($provider)?->settings ?? [];
        $settings = Arr::only($data, ['bucket', 'region', 'endpoint', 'access_url', 'access_key', 'secret']);
        foreach (['access_key', 'secret'] as $field) {
            $settings[$field] = filled($settings[$field] ?? null) ? $settings[$field] : ($previous[$field] ?? null);
            if (blank($settings[$field])) {
                throw ValidationException::withMessages(['data.'.$field => '请输入存储服务凭证。']);
            }
        }
        $profile = new StorageProfile(['provider' => $provider, 'settings' => $settings]);
        try {
            app(CloudObjectStorage::class)->test($profile);
        } catch (Throwable) {
            $this->data['access_key'] = $this->data['secret'] = null;
            throw ValidationException::withMessages(['data.access_url' => '连通性测试失败。请核对 Bucket、区域、访问域名及上传、读取、删除权限。']);
        }

        $activate = (bool) ($data['activate'] ?? false);
        DB::transaction(function () use ($profile, $activate): void {
            $profile->tested_at = now();
            $profile->save();
            if ($activate) {
                SystemConfiguration::write(PublicAssets::DEFAULT_KEY, ['profile_id' => $profile->id]);
            }
        });
        $this->fillProvider($provider);
        Notification::make()->success()->title($activate ? '连接测试通过，已设为默认存储' : '连接测试通过，配置已保存')->send();
    }

    private function fillProvider(string $provider): void
    {
        $settings = $provider === 'local' ? [] : ($this->latest($provider)?->settings ?? []);
        $this->form->fill([
            'region' => ['amazon_s3' => 'us-east-1', 'alibaba_oss' => 'cn-hangzhou'][$provider] ?? null,
            ...Arr::except($settings, ['access_key', 'secret']),
            'provider' => $provider, 'activate' => true,
        ]);
    }

    private function latest(string $provider): ?StorageProfile
    {
        return StorageProfile::query()->where('provider', $provider)->latest('id')->first();
    }
}

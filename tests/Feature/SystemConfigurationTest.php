<?php

namespace Tests\Feature;

use App\Filament\Pages\DefaultAiSettings;
use App\Filament\Pages\ObjectStorageSettings;
use App\Filament\Pages\TeamRateSettings;
use App\Jobs\QueueLanguageTranslations;
use App\Jobs\TranslateContent;
use App\Models\Administrator;
use App\Models\CloudAsset;
use App\Models\PromotionSetting;
use App\Models\StorageProfile;
use App\Models\SystemConfiguration;
use App\Services\CloudObjectStorage;
use App\Services\ContentAi;
use App\Services\PublicAssets;
use App\Services\PublicServiceEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class SystemConfigurationTest extends TestCase
{
    use RefreshDatabase;

    public function test_deepseek_is_prefilled_and_requires_a_key_before_activation(): void
    {
        $this->authenticateAdmin();
        Queue::fake();
        config(['content-ai.endpoint' => null, 'content-ai.model' => null, 'content-ai.key' => null]);
        $this->mock(PublicServiceEndpoint::class)->shouldReceive('requestOptions')
            ->with(ContentAi::DEEPSEEK_ENDPOINT)->once()->andReturn([]);
        Http::fake([ContentAi::DEEPSEEK_ENDPOINT => Http::response(['choices' => [['message' => ['content' => 'OK']]]])]);

        $form = Livewire::test(DefaultAiSettings::class)->assertSet('data.provider', 'DeepSeek')
            ->assertSet('data.endpoint', ContentAi::DEEPSEEK_ENDPOINT)->assertSet('data.model', ContentAi::DEEPSEEK_MODEL);
        $this->assertFalse(app(ContentAi::class)->configured());
        $form->call('save')->assertHasErrors('data.key');
        Http::assertNothingSent();
        Queue::assertNothingPushed();

        $form->set('data.key', 'deepseek-test-key')->call('save')->assertHasNoErrors()->assertSet('data.key', null);
        $this->assertTrue(app(ContentAi::class)->configured());
        Http::assertSent(fn (Request $request) => $request->url() === ContentAi::DEEPSEEK_ENDPOINT
            && $request->hasHeader('Authorization', 'Bearer deepseek-test-key')
            && $request['model'] === ContentAi::DEEPSEEK_MODEL && $request['thinking'] === ['type' => 'disabled']);
        Queue::assertPushed(QueueLanguageTranslations::class);
    }

    public function test_only_successful_ai_configuration_activates_and_the_key_is_secret(): void
    {
        $this->authenticateAdmin();
        Queue::fake();
        $endpoint = 'https://ai.example.test/v1/chat/completions';
        $this->mock(PublicServiceEndpoint::class)->shouldReceive('requestOptions')->with($endpoint)->andReturn([]);
        Http::fake([$endpoint => Http::sequence()->pushStatus(401)
            ->push(['choices' => [['message' => ['content' => 'OK']]]])
            ->push(['choices' => [['message' => ['content' => 'Translated']]]])]);

        $form = Livewire::test(DefaultAiSettings::class)->fillForm([
            'provider' => 'Example AI', 'endpoint' => $endpoint, 'model' => 'example-model',
            'key' => 'testing-key', 'timeout' => 15,
        ]);
        $form->call('save')->assertHasErrors('data.endpoint');
        $this->assertNull(SystemConfiguration::read(ContentAi::CONFIGURATION_KEY));
        Queue::assertNothingPushed();
        $form->set('data.key', 'testing-key')->call('save')->assertHasNoErrors()->assertSet('data.key', null);
        Queue::assertPushed(QueueLanguageTranslations::class, fn (QueueLanguageTranslations $job) => $job->language === 'es');
        app()->call([new QueueLanguageTranslations('es'), 'handle']);
        Queue::assertPushed(TranslateContent::class, fn (TranslateContent $job) => $job->key === 'support.greeting' && $job->language === 'es');
        Queue::assertPushed(TranslateContent::class, fn (TranslateContent $job) => str_starts_with($job->key, 'help.') && $job->language === 'es');

        $settings = SystemConfiguration::read(ContentAi::CONFIGURATION_KEY);
        $this->assertSame('testing-key', $settings['key']);
        $this->assertStringNotContainsString('testing-key', DB::table('system_configurations')->value('value'));
        $this->assertSame('Translated', app(ContentAi::class)->complete('Translate this.', ['text' => 'Text']));
        Http::assertSent(fn (Request $request) => $request->url() === $endpoint
            && $request->hasHeader('Authorization', 'Bearer testing-key') && $request['model'] === 'example-model');
        Livewire::test(DefaultAiSettings::class)->assertSet('data.key', null);
    }

    public function test_failed_storage_test_keeps_local_and_new_cloud_uploads_use_the_verified_profile(): void
    {
        $this->authenticateAdmin();
        $storage = Storage::fake('public');
        $objects = $this->mock(CloudObjectStorage::class)->makePartial();
        $objects->shouldReceive('test')->once()->andThrow(new RuntimeException('test failed'));
        $objects->shouldReceive('test')->once()->andReturnNull();
        $form = Livewire::test(ObjectStorageSettings::class)->set('data.provider', 'alibaba_oss')->fillForm([
            'provider' => 'alibaba_oss', 'bucket' => 'sample-bucket', 'region' => 'cn-hangzhou',
            'access_url' => 'https://assets.example.test', 'access_key' => 'testing-id', 'secret' => 'testing-secret', 'activate' => true,
        ]);

        $form->call('save')->assertHasErrors('data.access_url');
        $this->assertNull(SystemConfiguration::read(PublicAssets::DEFAULT_KEY));
        $localUrl = app(PublicAssets::class)->store(UploadedFile::fake()->image('local.png'), 'images/test');
        $storage->assertExists(substr($localUrl, 9));

        $form->set('data.access_key', 'testing-id')->set('data.secret', 'testing-secret')
            ->call('save')->assertHasNoErrors()->assertSet('data.secret', null);
        $profile = StorageProfile::query()->sole();
        $this->assertSame($profile->id, SystemConfiguration::read(PublicAssets::DEFAULT_KEY)['profile_id']);
        $this->assertStringNotContainsString('testing-secret', DB::table('storage_profiles')->value('settings'));
        $objects->shouldReceive('put')->once()->with(
            Mockery::on(fn (StorageProfile $candidate) => $candidate->id === $profile->id),
            Mockery::on(fn (string $key) => str_starts_with($key, 'images/test/')),
            Mockery::on(is_resource(...)),
            'image/png',
        );
        $url = app(PublicAssets::class)->store(UploadedFile::fake()->image('cloud.png'), 'images/test');
        $asset = CloudAsset::query()->sole();
        $this->assertSame('https://assets.example.test/'.$asset->object_key, $url);
        $objects->shouldReceive('delete')->once()->with(Mockery::on(fn ($candidate) => $candidate->id === $profile->id), $asset->object_key);
        app(PublicAssets::class)->delete($url);
        $this->assertModelMissing($asset);
        $storage->assertExists(substr($localUrl, 9));
    }

    public function test_team_settings_update_existing_basis_point_fields_only(): void
    {
        $this->authenticateAdmin();
        $previous = PromotionSetting::current();

        Livewire::test(TeamRateSettings::class)->fillForm([
            'level_one_bps' => '6.25', 'level_two_bps' => '2.50', 'level_three_bps' => '0.12',
        ])->call('save')->assertHasNoErrors();

        $this->assertSame([1 => 625, 2 => 250, 3 => 12], PromotionSetting::current()->commissionRates());
        $this->assertSame($previous->egg_target_cents, PromotionSetting::current()->egg_target_cents);
    }

    private function authenticateAdmin(): void
    {
        $this->actingAs(Administrator::query()->create([
            'name' => 'Admin', 'username' => 'settings', 'password' => 'test-password',
        ]), 'admin');
    }
}

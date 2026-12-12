<?php

namespace Tests\Feature;

use App\Filament\Pages\SupportSettings;
use App\Filament\Resources\ContentLanguageResource\Pages\ManageContentLanguages;
use App\Filament\Resources\HelpArticleResource\Pages\CreateHelpArticle;
use App\Filament\Resources\HelpArticleResource\Pages\EditHelpArticle;
use App\Filament\Resources\LanguageEntryResource\Pages\EditLanguageEntry;
use App\Filament\Resources\RentalProjectResource;
use App\Filament\Resources\RentalProjectResource\Pages\EditRentalProject;
use App\Filament\Resources\SiteContentResource\Pages\EditSiteContent;
use App\Jobs\TranslateContent;
use App\Jobs\QueueLanguageTranslations;
use App\Models\Administrator;
use App\Models\ContentLanguage;
use App\Models\ContentSource;
use App\Models\HelpArticle;
use App\Models\User;
use App\Services\ContentCatalog;
use App\Services\FrontendCopy;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class ContentSupportTest extends TestCase
{
    use RefreshDatabase;

    public function test_member_language_packs_use_rental_account_wording(): void
    {
        $chinese = $this->getJson('/api/v1/languages/zh-CN/pack')->assertOk()->json('data.messages');
        $this->assertSame('出租账号', $chinese['projects']);
        $this->assertSame('暂无出租账号', $chinese['homepage.noRentalProjectsToDisplay']);
        $this->assertSame('查看出租账号', $chinese['rental.browseRentalAccounts']);

        $english = $this->getJson('/api/v1/languages/en/pack')->assertOk()->json('data.messages');
        $this->assertSame('Rental accounts', $english['projects']);
        $this->assertSame('Browse rental accounts', $english['rental.browseRentalAccounts']);

        $article = $this->getJson('/api/v1/help/articles/rental?language=zh-CN')->assertOk()->json('data.body.text');
        $this->assertStringContainsString('选择你要出租的账号类型', $article);
    }

    public function test_public_language_pack_and_ordered_help_are_available(): void
    {
        $this->getJson('/api/v1/languages')->assertOk()->assertJsonPath('data.default', 'zh-CN')
            ->assertJsonPath('data.languages.1.code', 'en');
        $this->getJson('/api/v1/languages/en/pack')->assertOk()->assertJsonPath('data.messages.home', 'Home')
            ->assertJson(['data' => ['messages' => [
                'account.changePassword' => 'Change password',
                'funds.confirmWithdrawal' => 'Confirm withdrawal',
                'rental.confirmRental' => 'Confirm rental',
                'investment.confirmInvestment' => 'Confirm investment',
                'engagement.send' => 'Send',
            ]]]);
        $this->getJson('/api/v1/help/articles?language=en')->assertOk()->assertJsonPath('data.0.slug', 'rental');
        $this->getJson('/api/v1/help/payout-address?language=en')->assertOk()
            ->assertJsonPath('data.slug', 'bep20');
    }

    public function test_released_member_guides_are_linked_and_rendered(): void
    {
        $list = $this->getJson('/api/v1/help/articles')->assertOk();
        foreach (['rental', 'shop', 'bep20', 'deposit', 'withdrawal', 'investment'] as $slug) {
            $list->assertJsonFragment(['slug' => $slug]);
        }
        foreach (['funds', 'team-guide', 'agent-rules', 'egg-rules', 'claude-registration', 'chatgpt-registration', 'gemini-registration'] as $slug) {
            $list->assertJsonMissing(['slug' => $slug]);
        }

        $payoutGuide = $this->getJson('/api/v1/help/payout-address')->assertOk()->json('data.body_html');
        $this->assertStringContainsString('src="/help/binance-bep20-en.png"', $payoutGuide);
        $this->assertStringContainsString('https://www.binance.com/en/download', $payoutGuide);
        $this->assertStringContainsString('<table>', $this->getJson('/api/v1/help/articles/team-guide')->assertOk()->json('data.body_html'));
        $this->assertStringContainsString('历史投资订单', $this->getJson('/api/v1/help/articles/investment')->assertOk()->json('data.body_html'));
        $this->assertStringContainsString('3652AI', $this->getJson('/api/v1/content')->assertOk()->json('data.about.body.text'));
        $this->assertStringContainsString('月付订阅', $this->getJson('/api/v1/content')->assertOk()->json('data.rental.terms.text'));

        $claude = $this->getJson('/api/v1/help/articles/claude-registration?language=zh-CN')->assertOk()
            ->assertJsonPath('data.title.text', 'Claude App 使用教程：下载、注册与订阅')->json('data.body_html');
        $this->assertStringContainsString('第一步：下载 App', $claude);
        $this->assertStringContainsString('取消与退款', $claude);
        $this->assertStringContainsString('https://play.google.com/store/apps/details?id=com.anthropic.claude', html_entity_decode($claude));
        foreach (['app-store.png', 'subscriptions.png'] as $name) {
            $path = 'images/articles/claude-app-tutorial-2026-12-12/'.$name;
            $this->assertStringContainsString('src="/storage/'.$path.'"', $claude);
            $this->assertTrue(\Illuminate\Support\Facades\Storage::disk('public')->exists($path));
        }
        $this->getJson('/api/v1/help/articles/claude-registration?language=en')->assertOk()
            ->assertJsonPath('data.title.text', 'Claude app guide: Download, sign up, and subscribe');


        $member = User::factory()->create();
        foreach (['Claude Pro' => 'claude', 'ChatGPT Plus' => 'chatgpt', 'Gemini' => 'gemini'] as $name => $provider) {
            $project = \App\Models\RentalProject::query()->create(['name' => $name, 'cost_cents' => 0, 'daily_cents' => 100, 'days' => 30, 'application_fields' => []]);
            $this->withToken($member->issueApiToken())->getJson("/api/v1/rentals/projects/{$project->id}")
                ->assertOk()->assertJsonPath('data.registration_tutorial_slug', "{$provider}-registration");
        }
    }


    public function test_google_app_password_guide_is_an_editable_help_center_article(): void
    {
        $slug = 'google-app-password';
        $url = "/api/v1/help/articles/{$slug}";
        $this->getJson('/api/v1/help/articles')->assertOk()->assertJsonFragment(['slug' => $slug]);
        $article = HelpArticle::query()->where('slug', $slug)->firstOrFail();
        $this->assertSame(HelpArticle::HELP_CENTER, $article->type);
        $body = $this->getJson($url)->assertOk()->json('data.body_html');
        $this->assertStringContainsString('3652AI', $body);
        $this->assertStringContainsString('https://myaccount.google.com/apppasswords', $body);

        $administrator = Administrator::query()->create([
            'name' => 'Content Editor', 'email' => 'guide-editor@example.com', 'password' => 'test-admin-password',
        ]);
        $this->actingAs($administrator, 'admin');
        Livewire::test(EditHelpArticle::class, ['record' => $article->getRouteKey()])
            ->fillForm(['title' => '新版密码教程', 'body' => '<p><strong>新的操作说明</strong></p>'])
            ->call('save')->assertHasNoFormErrors();

        $this->getJson($url)->assertOk()->assertJsonPath('data.title.text', '新版密码教程')
            ->assertJsonPath('data.body_html', '<p><strong>新的操作说明</strong></p>');
    }


    public function test_account_cost_notice_is_managed_in_article_center(): void
    {
        $this->actingAs(Administrator::query()->create([
            'name' => 'Cost Editor', 'email' => 'cost-editor@example.test', 'password' => 'test-admin-password',
        ]), 'admin');

        $this->get('/admin/site-contents')->assertOk()->assertDontSee('/admin/site-contents/pack.rental.accountCostTitle/edit');
        $article = HelpArticle::query()->where('slug', 'account-cost')->firstOrFail();
        $this->assertSame('cost_notice', $article->type);
        $this->get('/admin/help-articles/'.$article->getRouteKey().'/edit')->assertOk()
            ->assertSee('自行出租正文')->assertSee('商城购入正文');
        $url = '/api/v1/help/articles/account-cost';
        $this->assertStringContainsString('{price}', $this->getJson($url)->assertOk()->json('data.shop_body_html'));
        $this->getJson('/api/v1/help/articles')->assertJsonMissing(['slug' => 'account-cost']);

        Livewire::test(EditHelpArticle::class, ['record' => $article->getRouteKey()])
            ->fillForm([
                'title' => '更新的成本提示',
                'body' => '<p>更新的参考成本正文。</p>',
                'shop_body' => '<p>实际购买价为 {price}。</p>',
            ])->call('save')->assertHasNoFormErrors();
        $this->getJson($url)->assertOk()->assertJsonPath('data.title.text', '更新的成本提示')
            ->assertJsonPath('data.body_html', '<p>更新的参考成本正文。</p>')
            ->assertJsonPath('data.shop_body_html', '<p>实际购买价为 {price}。</p>');

        Livewire::test(EditHelpArticle::class, ['record' => $article->getRouteKey()])
            ->fillForm(['published' => false])->call('save')->assertHasFormErrors(['published']);
    }


    public function test_language_caches_revalidate_when_the_pack_or_its_fallback_changes(): void
    {
        $directory = '/api/v1/languages';
        $spanishPack = '/api/v1/languages/es/pack';
        $validators = [];
        foreach ([$directory, $spanishPack] as $path) {
            $response = $this->getJson($path)->assertOk()->assertHeaderContains('Cache-Control', 'public')
                ->assertHeaderContains('Cache-Control', 'no-cache');
            $validators[$path] = $response->headers->get('ETag');
            $this->assertNotNull($validators[$path]);
            $this->getJson($path, ['If-None-Match' => $validators[$path]])->assertStatus(304);
        }

        $fallback = ContentLanguage::findOrFail('en');
        $fallback->update(['pack' => $fallback->pack + ['cacheProbe' => 'New copy', 'invalidCopy' => '新增文案'],
            'pack_version' => $fallback->pack_version + 1]);
        $newDirectory = $this->getJson($directory, ['If-None-Match' => $validators[$directory]])->assertOk();
        $this->assertNotSame($validators[$directory], $newDirectory->headers->get('ETag'));

        $newPack = $this->getJson($spanishPack, ['If-None-Match' => $validators[$spanishPack]])->assertOk()
            ->assertJsonPath('data.messages.cacheProbe', 'New copy')->assertJsonMissingPath('data.messages.invalidCopy');
        $this->assertNotSame($validators[$spanishPack], $newPack->headers->get('ETag'));
    }

    public function test_major_languages_publish_complete_interface_packs(): void
    {
        $codes = [
            'hi',
            'es',
            'ar',
            'fr',
            'bn',
            'pt',
            'id',
            'ur',
        ];
        $this->getJson('/api/v1/languages')->assertOk()
            ->assertJsonPath('data.languages.*.code', ['zh-CN', 'en', ...$codes]);

        $source = ContentLanguage::findOrFail('zh-CN')->pack;
        foreach ($codes as $code) {
            $response = $this->getJson("/api/v1/languages/{$code}/pack")->assertOk()
                ->assertJsonPath('data.code', $code);
            $pack = ContentLanguage::findOrFail($code)->pack;

            $this->assertSame([], array_diff_key($source, $pack), "Missing {$code} entries");
            foreach ($source as $key => $text) {
                $this->assertNotSame('', trim($pack[$key]), "Blank {$code} translation: {$key}");
                $this->assertTrue(FrontendCopy::preservesPlaceholders($text, $pack[$key]), "Altered {$code} placeholders: {$key}");
            }
            $this->assertNotSame('Home', $pack['home']);
            $response->assertJsonPath('data.messages.home', $pack['home']);
        }
    }

    public function test_new_interface_copy_has_native_translations_and_keeps_placeholders(): void
    {
        $source = json_decode(file_get_contents(database_path('data/interface-copy/source.json')), true, flags: JSON_THROW_ON_ERROR);
        $this->getJson('/api/v1/languages/zh-CN/pack')->assertJsonPath('data.messages.shop', '商城');
        $this->getJson('/api/v1/languages/en/pack')->assertJsonPath('data.messages.shop', 'Shop');
        $shops = ['ar' => 'المتجر', 'bn' => 'দোকান', 'es' => 'Tienda', 'fr' => 'Boutique',
            'hi' => 'दुकान', 'id' => 'Toko', 'pt' => 'Loja', 'ur' => 'دکان'];
        foreach ($shops as $code => $name) {
            $pack = ContentLanguage::findOrFail($code)->pack;
            $this->getJson("/api/v1/languages/{$code}/pack")->assertJsonPath('data.messages.shop', $name);
            $this->assertNotSame($source['shopOrders'][1], $pack['shopOrders']);
            foreach ($source as $key => [$chinese]) {
                $this->assertArrayHasKey($key, $pack);
                $this->assertTrue(FrontendCopy::preservesPlaceholders($chinese, $pack[$key]), "{$code}: {$key}");
                $this->assertFalse(ContentCatalog::hasHan($pack[$key]), "{$code}: {$key}");
            }
        }
    }

    public function test_home_tagline_uses_the_new_copy_in_every_enabled_language(): void
    {
        $expected = '出租你的AI账号，每月获超50%的收益';
        foreach (ContentLanguage::query()->where('enabled', true)->get() as $language) {
            $tagline = $language->pack['intro'];
            $this->assertMatchesRegularExpression('/(?:50|৫০)\s*[%٪]/u', $tagline);
            $this->getJson('/api/v1/content?language='.$language->code)->assertOk()
                ->assertJsonPath('data.home.tagline.source_text', $expected)
                ->assertJsonPath('data.home.tagline.text', $tagline)
                ->assertJsonPath('data.home.tagline.translation_status', $language->code === 'zh-CN' ? 'source' : 'translated');
        }

        DB::table('content_translations')->where('content_key', 'home.tagline')->where('language_code', 'es')->delete();
        $this->getJson('/api/v1/content?language=es')->assertOk()
            ->assertJsonPath('data.home.tagline.text', ContentLanguage::findOrFail('es')->pack['intro'])
            ->assertJsonPath('data.home.tagline.translation_status', 'fallback');
    }

    public function test_an_unversioned_project_can_display_its_chinese_fallback(): void
    {
        $catalog = app(ContentCatalog::class);
        $this->assertSame([
            'text' => '旧项目', 'source_text' => '旧项目', 'version' => 0, 'translation_status' => 'source',
        ], $catalog->text('rental_projects.100.name', 'zh-CN', '旧项目'));
        $this->assertSame([
            'text' => '旧项目', 'source_text' => '旧项目', 'version' => 0, 'translation_status' => 'missing',
        ], $catalog->text('rental_projects.100.name', 'en', '旧项目'));
        $this->assertSame([
            'text' => null, 'source_text' => null, 'version' => 0, 'translation_status' => 'missing',
        ], $catalog->text('rental_projects.100.name', 'en'));
    }

    public function test_only_a_translation_for_the_current_source_version_is_visible(): void
    {
        Queue::fake();
        config(['content-ai.endpoint' => 'https://example.test/chat/completions', 'content-ai.model' => 'test-model']);
        Http::fake(['example.test/*' => Http::response(['choices' => [['message' => ['content' => 'Current translation']]]])]);
        $catalog = app(ContentCatalog::class);
        $first = $catalog->publish('home.tagline', '首版中文内容');
        $second = $catalog->publish('home.tagline', '最新版中文内容');
        $this->assertSame($first->version + 1, $second->version);
        Queue::assertPushed(TranslateContent::class, fn (TranslateContent $job) => $job->version === $second->version);

        $this->getJson('/api/v1/content?language=en')->assertOk()
            ->assertJsonPath('data.home.tagline.text', null)
            ->assertJsonPath('data.home.tagline.translation_status', 'pending');
        app()->call([new TranslateContent('home.tagline', 'en', $first->version), 'handle']);
        Http::assertNothingSent();
        app()->call([new TranslateContent('home.tagline', 'en', $second->version), 'handle']);

        $this->getJson('/api/v1/content?language=en')->assertOk()
            ->assertJsonPath('data.home.tagline.text', 'Current translation')
            ->assertJsonPath('data.home.tagline.source_text', '最新版中文内容')
            ->assertJsonPath('data.home.tagline.translation_status', 'translated');
        $this->getJson('/api/v1/content?language=es')->assertOk()
            ->assertJsonPath('data.home.tagline.text', 'Current translation')
            ->assertJsonPath('data.home.tagline.translation_status', 'fallback');
        $this->getJson('/api/v1/content?language=zh-CN')->assertOk()
            ->assertJsonPath('data.home.tagline.text', '最新版中文内容');
        $this->getJson('/api/v1/content/versions?language=en&keys[]=home.tagline')->assertOk()
            ->assertJson(['data' => ['versions' => ['home.tagline' => ['version' => $second->version]]]]);
    }

    public function test_language_pack_updates_after_translation_and_keeps_manual_corrections(): void
    {
        Queue::fake();
        config(['content-ai.endpoint' => 'https://example.test/chat/completions', 'content-ai.model' => 'test-model']);
        Http::fake(['example.test/*' => Http::response(['choices' => [['message' => ['content' => 'AI about our company']]]])]);

        $copy = app(FrontendCopy::class);
        $source = ContentSource::findOrFail('pack.account.aboutUs');
        $oldVersion = ContentLanguage::findOrFail('en')->pack_version;
        $edited = $copy->save($source, '了解我们 ', []);
        Queue::assertPushed(TranslateContent::class, fn (TranslateContent $job) => $job->key === $edited->key && $job->language === 'en');
        app()->call([new TranslateContent($edited->key, 'en', $edited->version), 'handle']);
        $this->assertGreaterThan($oldVersion, ContentLanguage::findOrFail('en')->pack_version);
        $this->getJson('/api/v1/languages/en/pack')->assertOk()
            ->assertJsonFragment(['account.aboutUs' => 'AI about our company ']);

        $copy->save($edited, $edited->source_text, ['en' => 'Editor about us']);
        $latest = $copy->save($edited, '认识我们', []);
        app()->call([new TranslateContent($latest->key, 'en', $latest->version), 'handle']);
        Http::assertSentCount(1);
        $this->getJson('/api/v1/languages/en/pack')->assertOk()
            ->assertJsonFragment(['account.aboutUs' => 'Editor about us']);
    }

    public function test_support_settings_accept_chinese_and_queue_missing_public_translations(): void
    {
        $this->actingAs(Administrator::create([
            'name' => 'Support Editor', 'email' => 'editor@example.test', 'password' => 'test-password',
        ]), 'admin');
        Queue::fake();
        config(['content-ai.endpoint' => 'https://example.test/chat/completions', 'content-ai.model' => 'test-model']);
        Http::fake(['example.test/*' => Http::response(['choices' => [['message' => ['content' => 'Welcome to customer support.']]]])]);
        $label = ContentSource::findOrFail('support.handoff_label');
        foreach (['en' => 'Contact our team', 'es' => null] as $language => $translation) {
            DB::table('content_translations')->updateOrInsert(['content_key' => $label->key, 'language_code' => $language], [
                'source_version' => $label->version, 'translation' => $translation, 'status' => $translation ? 'translated' : 'source',
            ]);
        }
        $settings = Livewire::test(SupportSettings::class)->assertSee('客服文案只需填写简体中文')
            ->fillForm([
                'name' => '会员服务中心', 'greeting' => '<p>欢迎联系会员客服。</p>', 'handoff_message' => '<p>请稍候，人工客服将协助您。</p>',
                'ai_rules' => '<p>内部回复规则。</p>', 'handoff_url' => 'https://example.test/support',
            ])->call('save')->assertHasNoFormErrors();
        $this->assertArrayNotHasKey('translations', $settings->get('data'));
        $greeting = ContentSource::findOrFail('support.greeting');
        $this->assertSame('欢迎联系会员客服。', $greeting->source_text);
        $this->assertSame($label->version, $label->fresh()->version);

        foreach (ContentLanguage::query()->where('enabled', true)->where('code', '!=', ContentCatalog::DEFAULT_LANGUAGE)->pluck('code') as $language) {
            foreach (['support.name', 'support.greeting', 'support.handoff_message'] as $key) {
                Queue::assertPushed(TranslateContent::class, fn (TranslateContent $job) => $job->key === $key && $job->language === $language);
            }
        }
        Queue::assertPushed(TranslateContent::class, fn (TranslateContent $job) => $job->key === $label->key && $job->language === 'es');
        Queue::assertNotPushed(TranslateContent::class, fn (TranslateContent $job) => $job->language === 'zh-CN'
            || in_array($job->key, ContentCatalog::SETTINGS, true) || ($job->key === $label->key && $job->language === 'en'));
        $this->assertDatabaseHas('content_translations', ['content_key' => $label->key, 'language_code' => 'en', 'translation' => 'Contact our team']);

        app()->call([new TranslateContent($greeting->key, 'en', $greeting->version), 'handle']);
        $this->assertDatabaseHas('content_translations', ['content_key' => $greeting->key, 'language_code' => 'en', 'translation' => 'Welcome to customer support.']);
        $this->getJson('/api/v1/support/guest/conversation?language=en&session_id='.(string) Str::uuid())->assertOk()
            ->assertJsonPath('data.greeting.text', 'Welcome to customer support.');
    }

    public function test_support_history_is_resumable_and_scoped_to_its_member(): void
    {
        config(['content-ai.endpoint' => 'https://example.test/chat/completions', 'content-ai.model' => 'test-model']);
        Http::fake(['example.test/*' => Http::response(['choices' => [['message' => ['content' => json_encode([
            'answer' => 'Choose BEP20 in your wallet.', 'article_slugs' => ['bep20'],
        ])]]]])]);
        $member = User::factory()->create();
        $other = User::factory()->create();
        $this->getJson('/api/v1/support/conversation')->assertUnauthorized();
        $this->withToken($member->issueApiToken())->postJson('/api/v1/support/messages', [
            'message' => 'Where is my BEP20 address?', 'language' => 'en',
        ])->assertCreated()->assertJsonPath('data.reply.message', 'Choose BEP20 in your wallet.');
        Http::assertSent(fn ($request) => str_contains(json_encode($request['messages'], JSON_UNESCAPED_UNICODE), '如何获得 BEP20 地址'));
        $this->getJson('/api/v1/support/conversation?language=en')->assertOk()
            ->assertJsonCount(2, 'data.messages')->assertJsonPath('data.messages.1.role', 'assistant');
        $this->withToken($other->issueApiToken())->getJson('/api/v1/support/conversation')->assertOk()
            ->assertJsonCount(0, 'data.messages');
    }

    public function test_guest_support_answers_public_questions_without_creating_member_history(): void
    {
        config(['content-ai.endpoint' => 'https://example.test/chat/completions', 'content-ai.model' => 'test-model']);
        Http::fake(['example.test/*' => Http::response(['choices' => [['message' => ['content' => json_encode([
            'answer' => 'Use BEP20 for the payout address.', 'article_slugs' => ['bep20'],
        ])]]]])]);
        $this->postJson('/api/v1/support/guest', ['message' => 'Which payout network?', 'language' => 'en'])
            ->assertOk()->assertJsonPath('data.reply', 'Use BEP20 for the payout address.');
        Http::assertSent(fn ($request) => json_decode($request['messages'][1]['content'], true)['history'] === []);
        $this->assertDatabaseHas('support_conversations', ['user_id' => null]);
        $this->assertDatabaseCount('support_exchanges', 1);
    }

    public function test_support_uses_published_articles_and_public_site_copy_as_knowledge(): void
    {
        config(['content-ai.endpoint' => 'https://example.test/chat/completions', 'content-ai.model' => 'test-model']);
        ContentSource::findOrFail('home.tagline')->update(['source_text' => '站点承诺按天结算。']);
        ContentSource::updateOrCreate(['key' => 'internal.secret'], ['source_text' => '私有测试资料', 'version' => 1]);
        HelpArticle::create(['slug' => 'published-material', 'title' => '公开规则素材',
            'body' => '<p>这是公开的办理规则。</p>', 'type' => 'other', 'published' => true, 'sort_order' => 1]);
        HelpArticle::create(['slug' => 'draft-material', 'title' => '未发布素材',
            'body' => '这段资料还没有发布。', 'type' => 'other', 'published' => false, 'sort_order' => 0]);

        Http::fake(['example.test/*' => Http::sequence()
            ->push(['choices' => [['message' => ['content' => json_encode([
                'answer' => '站点承诺按天结算。', 'article_slugs' => [], 'copy_keys' => ['home.tagline'],
            ])]]]])
            ->push(['choices' => [['message' => ['content' => json_encode([
                'answer' => '这是内部规则。', 'article_slugs' => ['draft-material'], 'copy_keys' => [],
            ])]]]])]);

        $this->postJson('/api/v1/support/guest', ['message' => '请介绍站点结算方式。', 'language' => 'zh-CN'])
            ->assertOk()->assertJsonPath('data.reply', '站点承诺按天结算。');
        $this->postJson('/api/v1/support/guest', ['message' => '其他详细规则是什么？', 'language' => 'zh-CN'])
            ->assertOk()->assertJsonPath('data.state', 'handoff');

        Http::assertSent(function ($request): bool {
            $payload = json_decode($request['messages'][1]['content'], true);
            $slugs = array_column($payload['articles'] ?? [], 'slug');
            $copy = array_column($payload['site_copy'] ?? [], 'text', 'key');

            return in_array('published-material', $slugs, true)
                && ! in_array('draft-material', $slugs, true)
                && ($copy['home.tagline'] ?? null) === '站点承诺按天结算。'
                && ! isset($copy['internal.secret']);
        });
    }

    public function test_support_offers_human_handoff_without_an_ai_provider(): void
    {
        config(['content-ai.endpoint' => null, 'content-ai.model' => null]);
        Http::fake();
        app(ContentCatalog::class)->publish('support.handoff_url', 'https://example.test/manual');
        $this->postJson('/api/v1/support/guest', ['message' => 'Where is the payout address?', 'language' => 'en'])
            ->assertOk()->assertJsonPath('data.state', 'handoff')->assertJsonPath('data.handoff_url', 'https://example.test/manual');

        $member = User::factory()->create();
        $this->withToken($member->issueApiToken())->postJson('/api/v1/support/messages', [
            'message' => 'BEP20', 'language' => 'en', 'request_id' => 'ee857463-2e0a-4c6f-b61c-762dde93f301',
        ])->assertCreated()->assertJsonPath('data.reply.message', 'A human support agent can help with this question.')
            ->assertJsonPath('data.reply.role', 'system');
        Http::assertNothingSent();
    }

    public function test_a_failed_support_request_returns_handoff_without_duplicate_messages(): void
    {
        config(['content-ai.endpoint' => 'https://example.test/chat/completions', 'content-ai.model' => 'test-model']);
        Http::fake(['example.test/*' => Http::response([], 500)]);
        $member = User::factory()->create();
        $this->withToken($member->issueApiToken());
        $payload = ['request_id' => '93fabc9f-063e-44c3-a41c-6d6ec626be09', 'message' => 'Unrelated question', 'language' => 'en'];
        $this->postJson('/api/v1/support/messages', $payload)->assertCreated()
            ->assertJsonPath('data.state', 'failed');
        $this->postJson('/api/v1/support/messages', $payload)->assertOk()
            ->assertJsonPath('data.reply.message', 'A human support agent can help with this question.');
        Http::assertSentCount(1);
        $this->getJson('/api/v1/support/conversation')->assertJsonCount(2, 'data.messages');
    }

    public function test_administrator_can_publish_content_and_edit_the_live_language_pack(): void
    {
        $administrator = Administrator::query()->create([
            'name' => 'Content Editor', 'email' => 'editor@example.com', 'password' => 'test-admin-password',
        ]);
        $this->actingAs($administrator, 'admin');
        $this->get('/admin/site-contents')->assertOk();
        $this->get('/admin/help-articles')->assertOk()->assertSee('文章中心')->assertSee('/admin/help-articles/create');
        $this->get('/admin/content-languages')->assertOk();

        Livewire::test(EditSiteContent::class, ['record' => 'home.tagline'])
            ->fillForm(['source_text' => '后台首页文案'])->call('save')->assertHasNoFormErrors();
        $this->getJson('/api/v1/content')->assertJsonPath('data.home.tagline.text', '后台首页文案');

        $this->get('/admin/help-articles/create')->assertOk();
        Livewire::test(CreateHelpArticle::class)
            ->fillForm(['sort_order' => 1, 'title' => '新文章', 'body' => '<p><strong>新正文</strong></p>'])
            ->call('create')->assertHasNoFormErrors();
        $article = HelpArticle::where('title', '新文章')->firstOrFail();
        $this->assertStringStartsWith('article-', $article->slug);
        $this->get('/admin/help-articles')->assertOk()->assertSee('/admin/help-articles/'.$article->getRouteKey().'/edit');
        $this->getJson('/api/v1/help/articles?language=en')->assertJsonPath('data.0.title.text', null);
        $this->getJson('/api/v1/help/articles?language=zh-CN')->assertJsonPath('data.0.title.text', '新文章');
        $this->getJson('/api/v1/help/articles/'.$article->slug)->assertJsonPath('data.body_html', '<p><strong>新正文</strong></p>');

        $payout = ContentSource::findOrFail('help.payout_slug');
        Livewire::test(EditSiteContent::class, ['record' => $payout->getRouteKey()])
            ->fillForm(['source_text' => $article->slug])->call('save')->assertHasNoFormErrors();
        $this->getJson('/api/v1/help/payout-address')->assertOk()->assertJsonPath('data.slug', $article->slug);
        $this->get('/admin/help-articles/'.$article->getRouteKey().'/edit')->assertOk();
        Livewire::test(EditHelpArticle::class, ['record' => $article->getRouteKey()])
            ->fillForm(['published' => false])
            ->call('save')->assertHasFormErrors(['published']);

        $english = ContentLanguage::findOrFail('en');
        Livewire::test(ManageContentLanguages::class)
            ->callAction(TestAction::make('edit')->table($english), ['label' => 'English'])
            ->assertHasNoActionErrors();
        $this->assertSame($english->pack, $english->fresh()->pack);
        $this->assertSame($english->pack_version, $english->fresh()->pack_version);

        Livewire::withQueryParams(['language' => 'en'])->test(EditLanguageEntry::class, ['record' => 'pack.home'])
            ->fillForm(['text' => 'Start'])->call('save')->assertHasNoFormErrors();
        $this->getJson('/api/v1/languages/en/pack')->assertOk()
            ->assertJsonPath('data.messages.home', 'Start')->assertJsonPath('data.version', $english->pack_version + 1);
    }

    public function test_a_saved_pack_entry_syncs_all_other_languages_from_the_latest_edit(): void
    {
        $this->actingAs(Administrator::query()->create([
            'name' => 'Pack Editor', 'email' => 'pack-sync@example.com', 'password' => 'test-admin-password',
        ]), 'admin');
        Queue::fake();
        config(['content-ai.endpoint' => null, 'content-ai.model' => null]);
        ContentLanguage::create(['code' => 'af', 'label' => 'Afrikaans', 'enabled' => false, 'pack' => [], 'pack_version' => 1]);
        $source = ContentSource::findOrFail('pack.home');
        app(FrontendCopy::class)->save($source, $source->source_text, ['es' => 'Old manual home']);

        Livewire::withQueryParams(['language' => 'zh-CN'])->test(EditLanguageEntry::class, ['record' => $source->key])
            ->fillForm(['text' => '门户'])->call('save')->assertHasNoFormErrors();
        $chineseEdit = $source->fresh();
        Queue::assertNothingPushed();
        $this->getJson('/api/v1/languages/zh-CN/pack')->assertOk()->assertJsonPath('data.messages.home', '门户');

        config(['content-ai.endpoint' => 'https://example.test/chat/completions', 'content-ai.model' => 'test-model']);
        app()->call([new QueueLanguageTranslations('es'), 'handle']);
        app()->call([new QueueLanguageTranslations('af'), 'handle']);
        foreach (['es', 'af'] as $language) {
            Queue::assertPushed(TranslateContent::class, fn (TranslateContent $job) =>
                $job->key === $source->key && $job->language === $language && $job->version === $chineseEdit->version);
        }

        Http::fake(['example.test/*' => Http::sequence()
            ->push(['choices' => [['message' => ['content' => 'Portal ES']]]])
            ->push(['choices' => [['message' => ['content' => '新入口']]]])
            ->push(['choices' => [['message' => ['content' => 'Nieuwe ingang']]]])]);
        app()->call([new TranslateContent($source->key, 'es', $chineseEdit->version), 'handle']);
        $this->getJson('/api/v1/languages/es/pack')->assertOk()->assertJsonPath('data.messages.home', 'Portal ES');

        Livewire::withQueryParams(['language' => 'en'])->test(EditLanguageEntry::class, ['record' => $source->key])
            ->fillForm(['text' => 'New entry'])->call('save')->assertHasNoFormErrors();
        $latest = $source->fresh();
        $this->assertSame('en', $latest->pack_source_locale);
        $this->assertSame('New entry', $latest->pack_source_text);
        foreach (ContentLanguage::query()->whereKeyNot('en')->pluck('code') as $language) {
            Queue::assertPushed(TranslateContent::class, fn (TranslateContent $job) =>
                $job->key === $source->key && $job->language === $language && $job->version === $latest->version);
        }
        app()->call([new TranslateContent($source->key, 'af', $chineseEdit->version), 'handle']);
        app()->call([new TranslateContent($source->key, 'zh-CN', $latest->version), 'handle']);
        app()->call([new TranslateContent($source->key, 'af', $latest->version), 'handle']);
        Http::assertSentCount(3);
        $this->assertSame('Nieuwe ingang', ContentLanguage::findOrFail('af')->pack['home']);
        $this->assertSame('新入口', $source->fresh()->source_text);
        $this->getJson('/api/v1/languages/zh-CN/pack')->assertOk()->assertJsonPath('data.messages.home', '新入口');
        $this->getJson('/api/v1/languages/en/pack')->assertOk()->assertJsonPath('data.messages.home', 'New entry');
    }

    public function test_article_center_classifies_articles_without_changing_active_rental_terms(): void
    {
        $administrator = Administrator::query()->create([
            'name' => 'Article Editor', 'email' => 'article-editor@example.com', 'password' => 'test-admin-password',
        ]);
        $this->actingAs($administrator, 'admin');
        $terms = $this->getJson('/api/v1/content')->json('data.rental.terms');

        foreach ([HelpArticle::REGISTRATION_TUTORIAL, 'rental_terms'] as $type) {
            Livewire::test(CreateHelpArticle::class)
                ->fillForm([
                    'type' => $type, 'title' => '新文章', 'body' => '正文',
                ])->call('create')->assertHasNoFormErrors();
            $slug = HelpArticle::where('type', $type)->latest('id')->firstOrFail()->slug;
            $this->getJson("/api/v1/help/articles/{$slug}")->assertOk()->assertJsonPath('data.type', $type);
            $this->getJson('/api/v1/help/articles')->assertJsonMissing(['slug' => $slug]);
        }

        $this->getJson('/api/v1/help/articles')->assertJsonPath('data.0.type', HelpArticle::HELP_CENTER);
        $this->getJson('/api/v1/content')->assertJsonPath('data.rental.terms', $terms);
    }

    public function test_business_copy_is_edited_from_its_owner_and_project_saves_queue_translations(): void
    {
        $this->actingAs(Administrator::query()->create([
            'name' => 'Copy Editor', 'email' => 'copy-editor@example.com', 'password' => 'test-admin-password',
        ]), 'admin');
        $project = \App\Models\RentalProject::query()->create([
            'name' => '账号项目', 'cost_cents' => 1000, 'daily_cents' => 100, 'days' => 7,
            'description' => '<p>原商品描述</p>',
            'application_fields' => [['key' => 'account', 'label' => '账号', 'type' => 'text', 'required' => true]],
        ]);
        RentalProjectResource::publish($project);

        $description = "rental_projects.{$project->id}.description";
        $source = ContentSource::findOrFail($description);
        app(FrontendCopy::class)->save($source, $source->source_text, ['es' => 'Descripción revisada']);
        $duplicateKeys = [$description, "rental_projects.{$project->id}.name", "rental_projects.{$project->id}.fields.account",
            'help.rental.title', 'support.name', 'support.greeting', 'support.avatar_url', 'pack.home'];
        $list = $this->get('/admin/site-contents')->assertOk()->assertSee('文案管理');
        foreach ($duplicateKeys as $key) {
            $list->assertDontSee('/admin/site-contents/'.$key.'/edit');
            $this->get('/admin/site-contents/'.$key.'/edit')->assertNotFound();
        }

        Queue::fake();
        config(['content-ai.endpoint' => 'https://example.test/chat/completions', 'content-ai.model' => 'test-model']);
        Http::fake(['example.test/*' => Http::response(['choices' => [['message' => ['content' => 'Project introduction']]]])]);
        Livewire::test(EditRentalProject::class, ['record' => $project->id])
            ->fillForm(['description' => '<p>新的商品描述</p>'])->call('save')->assertHasNoFormErrors();

        $source = ContentSource::findOrFail($description);
        $this->assertSame('新的商品描述', $project->refresh()->description);
        $this->assertSame($project->description, $source->source_text);
        Queue::assertPushed(TranslateContent::class, fn (TranslateContent $job) => $job->key === $description && $job->language === 'en');
        Queue::assertNotPushed(TranslateContent::class, fn (TranslateContent $job) => $job->key === $description && $job->language === 'es');
        app()->call([new TranslateContent($description, 'en', $source->version), 'handle']);
        $this->withToken(User::factory()->create()->issueApiToken())->getJson("/api/v1/rentals/projects/{$project->id}?language=en")
            ->assertOk()->assertJsonPath('data.description.text', 'Project introduction');
        $this->getJson("/api/v1/rentals/projects/{$project->id}?language=es")
            ->assertOk()->assertJsonPath('data.description.text', 'Descripción revisada');
    }

    public function test_editing_site_articles_preserves_safe_formatting_and_the_existing_terms_version(): void
    {
        $this->actingAs(Administrator::query()->create([
            'name' => 'Copy Editor', 'email' => 'site-prose@example.test', 'password' => 'test-admin-password',
        ]), 'admin');
        $terms = HelpArticle::query()->where('slug', 'rental-terms')->firstOrFail();
        $about = HelpArticle::query()->where('slug', 'about')->firstOrFail();
        $this->get('/admin/site-contents')->assertOk()->assertDontSee('/admin/site-contents/rental.terms/edit');
        $initial = $this->getJson('/api/v1/content')->assertOk()->json('data.rental.terms');
        $termsUrl = '/api/v1/help/articles/rental-terms';
        $this->getJson($termsUrl)->assertOk()->assertJsonPath('data.body.version', $initial['version'])
            ->assertJsonPath('data.body_html', $initial['html']);

        Livewire::test(EditHelpArticle::class, ['record' => $terms->getRouteKey()])
            ->fillForm(['title' => '最新租赁条款', 'body' => '<h2>租赁条款</h2><p onclick="alert(1)"><strong>每天结算</strong></p>'])
            ->call('save')->assertHasNoFormErrors();
        Livewire::test(EditHelpArticle::class, ['record' => $about->getRouteKey()])
            ->fillForm(['title' => '关于平台', 'body' => '<p><em>关于页</em></p>', 'translations' => ['en' => '<p><em>About us</em></p>']])
            ->call('save')->assertHasNoFormErrors();

        $html = '<h2>租赁条款</h2><p><strong>每天结算</strong></p>';
        $this->assertSame($html, ContentSource::findOrFail('rental.terms')->source_text);
        $this->getJson($termsUrl)->assertOk()->assertJsonPath('data.title.text', '最新租赁条款')
            ->assertJsonPath('data.body.version', $initial['version'] + 1)
            ->assertJsonPath('data.body_html', $html);
        $this->getJson('/api/v1/content')
            ->assertJsonPath('data.rental.terms.html', $html)
            ->assertJsonPath('data.rental.terms.text', "租赁条款\n每天结算")
            ->assertJsonPath('data.about.body.text', '关于页');
        $this->getJson('/api/v1/help/articles/about')->assertOk()->assertJsonPath('data.title.text', '关于平台')
            ->assertJsonPath('data.body_html', '<p><em>关于页</em></p>');
        $this->getJson('/api/v1/content?language=en')
            ->assertJsonPath('data.about.body.html', '<p><em>About us</em></p>')
            ->assertJsonPath('data.about.body.text', 'About us');
        Livewire::test(EditHelpArticle::class, ['record' => $terms->getRouteKey()])
            ->fillForm(['published' => false])->call('save')->assertHasFormErrors(['published']);
    }
}

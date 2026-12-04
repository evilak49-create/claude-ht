<?php

namespace Tests\Feature;

use App\Filament\Resources\ContentLanguageResource\Pages\ManageContentLanguages;
use App\Filament\Resources\HelpArticleResource\Pages\ManageHelpArticles;
use App\Filament\Resources\SiteContentResource\Pages\ManageSiteContent;
use App\Jobs\TranslateContent;
use App\Models\Administrator;
use App\Models\ContentLanguage;
use App\Models\ContentSource;
use App\Models\HelpArticle;
use App\Models\User;
use App\Services\ContentCatalog;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class ContentSupportTest extends TestCase
{
    use RefreshDatabase;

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
            ->assertJsonPath('data.home.tagline.text', '最新版中文内容')
            ->assertJsonPath('data.home.tagline.translation_status', 'pending');
        app()->call([new TranslateContent('home.tagline', 'en', $first->version), 'handle']);
        Http::assertNothingSent();
        app()->call([new TranslateContent('home.tagline', 'en', $second->version), 'handle']);

        $this->getJson('/api/v1/content?language=en')->assertOk()
            ->assertJsonPath('data.home.tagline.text', 'Current translation')
            ->assertJsonPath('data.home.tagline.source_text', '最新版中文内容')
            ->assertJsonPath('data.home.tagline.translation_status', 'translated');
        $this->getJson('/api/v1/content/versions?language=en&keys[]=home.tagline')->assertOk()
            ->assertJson(['data' => ['versions' => ['home.tagline' => ['version' => $second->version]]]]);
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
            ->assertOk()->assertExactJson(['data' => ['reply' => 'Use BEP20 for the payout address.']]);
        Http::assertSent(fn ($request) => json_decode($request['messages'][1]['content'], true)['history'] === []);
        $this->assertDatabaseCount('support_conversations', 0);
        $this->assertDatabaseCount('support_exchanges', 0);
    }

    public function test_support_can_use_published_articles_without_an_ai_provider(): void
    {
        config(['content-ai.endpoint' => null, 'content-ai.model' => null]);
        Http::fake();
        $article = $this->getJson('/api/v1/help/articles/bep20?language=en')->assertOk()->json('data.body.text');
        $this->postJson('/api/v1/support/guest', ['message' => 'Where is the payout address?', 'language' => 'en'])
            ->assertOk()->assertJsonPath('data.reply', $article);
        $this->postJson('/api/v1/support/guest', ['message' => 'How do I bake bread?', 'language' => 'en'])
            ->assertOk()->assertJsonPath('data.reply', 'The help center does not currently cover this question.');

        $member = User::factory()->create();
        $this->withToken($member->issueApiToken())->postJson('/api/v1/support/messages', [
            'message' => 'BEP20', 'language' => 'en', 'request_id' => 'ee857463-2e0a-4c6f-b61c-762dde93f301',
        ])->assertCreated()->assertJsonPath('data.reply.message', $article);
        Http::assertNothingSent();
    }

    public function test_a_failed_support_request_can_be_retried_without_duplicate_messages(): void
    {
        config(['content-ai.endpoint' => 'https://example.test/chat/completions', 'content-ai.model' => 'test-model']);
        Http::fake(['example.test/*' => Http::sequence()->pushStatus(500)->push([
            'choices' => [['message' => ['content' => '{"answer":"Unsupported article","article_slugs":["private"]}']]],
        ])]);
        $member = User::factory()->create();
        $this->withToken($member->issueApiToken());
        $payload = ['request_id' => '93fabc9f-063e-44c3-a41c-6d6ec626be09', 'message' => 'Unrelated question', 'language' => 'en'];
        $this->postJson('/api/v1/support/messages', $payload)->assertServiceUnavailable()
            ->assertJsonPath('data.state', 'failed');
        $this->postJson('/api/v1/support/messages', $payload)->assertOk()
            ->assertJsonPath('data.reply.message', 'The help center does not currently cover this question.');
        $this->postJson('/api/v1/support/messages', $payload)->assertOk();
        Http::assertSentCount(2);
        $this->getJson('/api/v1/support/conversation')->assertJsonCount(2, 'data.messages');
    }

    public function test_administrator_can_publish_content_and_edit_the_live_language_pack(): void
    {
        $administrator = Administrator::query()->create([
            'name' => 'Content Editor', 'email' => 'editor@example.com', 'password' => 'test-admin-password',
        ]);
        $this->actingAs($administrator, 'admin');
        $this->get('/admin/site-contents')->assertOk();
        $this->get('/admin/help-articles')->assertOk()->assertSee('文章中心');
        $this->get('/admin/content-languages')->assertOk();

        Livewire::test(ManageSiteContent::class)
            ->callAction(TestAction::make('edit')->table(ContentSource::findOrFail('home.tagline')), ['source_text' => '后台首页文案'])
            ->assertHasNoActionErrors();
        $this->getJson('/api/v1/content')->assertJsonPath('data.home.tagline.text', '后台首页文案');

        Livewire::test(ManageHelpArticles::class)
            ->callAction('create', ['slug' => 'new-help', 'sort_order' => 1, 'title' => '新文章', 'body' => '新正文', 'published' => true])
            ->assertHasNoActionErrors();
        $this->getJson('/api/v1/help/articles?language=en')->assertJsonPath('data.0.title.text', '新文章');

        $payout = ContentSource::findOrFail('help.payout_slug');
        Livewire::test(ManageSiteContent::class)
            ->callAction(TestAction::make('edit')->table($payout), ['source_text' => 'new-help'])
            ->assertHasNoActionErrors();
        $this->getJson('/api/v1/help/payout-address')->assertOk()->assertJsonPath('data.slug', 'new-help');
        Livewire::test(ManageHelpArticles::class)
            ->callAction(TestAction::make('edit')->table(HelpArticle::where('slug', 'new-help')->firstOrFail()), ['published' => false])
            ->assertHasActionErrors(['published']);

        $english = ContentLanguage::findOrFail('en');
        Livewire::test(ManageContentLanguages::class)
            ->callAction(TestAction::make('edit')->table($english), ['pack' => array_replace($english->pack, [
                'home' => 'Start', 'account.changePassword' => 'Update password',
            ])])
            ->assertHasNoActionErrors();
        $this->getJson('/api/v1/languages/en/pack')->assertOk()->assertJsonPath('data.messages.home', 'Start')->assertJsonPath('data.version', $english->pack_version + 1)
            ->assertJson(['data' => ['messages' => ['account.changePassword' => 'Update password']]]);
    }

    public function test_article_center_classifies_articles_without_changing_active_rental_terms(): void
    {
        $administrator = Administrator::query()->create([
            'name' => 'Article Editor', 'email' => 'article-editor@example.com', 'password' => 'test-admin-password',
        ]);
        $this->actingAs($administrator, 'admin');
        $terms = $this->getJson('/api/v1/content')->json('data.rental.terms');

        foreach ([
            'account-registration' => HelpArticle::REGISTRATION_TUTORIAL,
            'rental-policy-explainer' => 'rental_terms',
        ] as $slug => $type) {
            Livewire::test(ManageHelpArticles::class)
                ->callAction('create', [
                    'slug' => $slug, 'type' => $type, 'title' => '新文章', 'body' => '正文', 'published' => true,
                ])->assertHasNoActionErrors();
            $this->assertDatabaseHas('help_articles', ['slug' => $slug, 'type' => $type]);
            $this->getJson("/api/v1/help/articles/{$slug}")->assertOk()->assertJsonPath('data.type', $type);
            $this->getJson('/api/v1/help/articles')->assertJsonMissing(['slug' => $slug]);
        }

        $this->getJson('/api/v1/help/articles')->assertJsonPath('data.0.type', HelpArticle::HELP_CENTER);
        $this->getJson('/api/v1/content')->assertJsonPath('data.rental.terms', $terms);
    }

    public function test_copy_management_edits_both_interface_languages_and_project_fields(): void
    {
        $administrator = Administrator::query()->create([
            'name' => 'Copy Editor', 'email' => 'copy-editor@example.com', 'password' => 'test-admin-password',
        ]);
        $this->actingAs($administrator, 'admin');
        $this->get('/admin/site-contents')->assertOk()->assertSee('文案管理');

        $copy = ContentSource::findOrFail('pack.rental.agreeToTerms');
        Livewire::test(ManageSiteContent::class)
            ->callAction(TestAction::make('edit')->table($copy), [
                'source_text' => '我同意条款', 'translations' => ['en' => 'I agree to the terms'],
            ])->assertHasNoActionErrors();

        $this->getJson('/api/v1/languages/zh-CN/pack')->assertOk()
            ->assertJson(['data' => ['messages' => ['rental.agreeToTerms' => '我同意条款']]]);
        $this->getJson('/api/v1/languages/en/pack')->assertOk()
            ->assertJson(['data' => ['messages' => ['rental.agreeToTerms' => 'I agree to the terms']]]);

        $article = HelpArticle::query()->where('slug', 'rental')->firstOrFail();
        Livewire::test(ManageSiteContent::class)
            ->callAction(TestAction::make('edit')->table(ContentSource::findOrFail($article->contentKey('title'))), [
                'source_text' => '出租操作指南', 'translations' => ['en' => 'Rental guide'],
            ])->assertHasNoActionErrors();
        $this->assertSame('出租操作指南', $article->refresh()->title);
        $this->getJson('/api/v1/help/articles/rental?language=en')->assertOk()->assertJsonPath('data.title.text', 'Rental guide');

        $project = \App\Models\RentalProject::query()->create([
            'name' => '账号项目', 'cost_cents' => 1000, 'daily_cents' => 100, 'days' => 7,
            'application_fields' => [['key' => 'account', 'label' => '账号', 'type' => 'text', 'required' => true]],
        ]);
        \App\Filament\Resources\RentalProjectResource::publish($project);
        $field = ContentSource::findOrFail("rental_projects.{$project->id}.fields.account");
        Livewire::test(ManageSiteContent::class)
            ->callAction(TestAction::make('edit')->table($field), [
                'source_text' => '游戏平台账号', 'translations' => ['en' => 'Game platform account'],
            ])->assertHasNoActionErrors();
        $this->assertSame('游戏平台账号', $project->refresh()->application_fields[0]['label']);
        $this->withToken(User::factory()->create()->issueApiToken())->getJson("/api/v1/rentals/projects/{$project->id}?language=en")
            ->assertOk()->assertJsonPath('data.application_fields.0.label', 'Game platform account');
    }

}

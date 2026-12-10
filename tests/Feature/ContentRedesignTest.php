<?php

namespace Tests\Feature;

use App\Filament\Resources\AnnouncementResource\Pages\CreateAnnouncement;
use App\Filament\Resources\LanguageEntryResource\Pages\EditLanguageEntry;
use App\Filament\Resources\SupportConversationResource\Pages\ListSupportConversations;
use App\Jobs\TranslateContent;
use App\Models\Administrator;
use App\Models\Announcement;
use App\Models\ContentSource;
use App\Models\SupportConversation;
use App\Models\SupportExchange;
use App\Models\User;
use App\Services\ContentCatalog;
use App\Services\FrontendCopy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class ContentRedesignTest extends TestCase
{
    use RefreshDatabase;

    public function test_announcement_dismissal_follows_the_account_across_tokens(): void
    {
        $older = Announcement::create(['title' => '公告一', 'body' => '正文一', 'published_at' => now()->subDay()]);
        $newer = Announcement::create(['title' => '公告二', 'body' => '正文二', 'published_at' => now()]);
        Announcement::create(['title' => '隐藏公告', 'body' => '正文三']);
        $member = User::factory()->create();

        $this->getJson('/api/v1/announcements')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $newer->id)->assertJsonPath('data.0.body_html', '<p>正文二</p>');
        $this->withToken($member->issueApiToken())->postJson("/api/v1/announcements/{$newer->id}/dismiss")->assertOk();
        $this->withToken($member->issueApiToken())->getJson('/api/v1/member/announcements')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $older->id);
    }

    public function test_deleted_interface_translation_omits_chinese_and_preserves_placeholders(): void
    {
        $copy = app(FrontendCopy::class);
        $record = ContentSource::findOrFail('pack.engagement.countReadyToClaim');
        $copy->save($record, '{count} 笔可领取', ['en' => '{count} ready']);
        $this->getJson('/api/v1/languages/en/pack')
            ->assertJson(['data' => ['messages' => ['engagement.countReadyToClaim' => '{count} ready']]]);
        try {
            $copy->save($record, '{count} 笔可领取', ['en' => 'Ready']);
            $this->fail('Translations must keep the count placeholder.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('translations.en', $exception->errors());
        }
        $copy->save($record, '{count} 笔可领取', ['en' => '']);
        $pack = $this->getJson('/api/v1/languages/en/pack')->assertOk()->json('data.messages');
        $this->assertArrayNotHasKey('engagement.countReadyToClaim', $pack);
        $this->getJson('/api/v1/languages/zh-CN/pack')
            ->assertJson(['data' => ['messages' => ['engagement.countReadyToClaim' => '{count} 笔可领取']]]);
    }

    public function test_chinese_announcement_queues_translations_for_guest_and_member_endpoints(): void
    {
        $this->actingAs(Administrator::create([
            'name' => 'Editor', 'email' => 'translate@example.test', 'password' => 'content-test-password',
        ]), 'admin');
        Queue::fake();
        config(['content-ai.endpoint' => 'https://example.test/chat/completions', 'content-ai.model' => 'test-model']);
        Http::fake(['example.test/*' => Http::sequence()
            ->push(['choices' => [['message' => ['content' => 'Maintenance notice']]]])
            ->push(['choices' => [['message' => ['content' => '<p onclick="alert(1)">Back tomorrow.</p>']]]])]);

        Livewire::test(CreateAnnouncement::class)->fillForm(['title' => '维护通知', 'body' => '<p>明天恢复。</p>'])
            ->call('create')->assertHasNoFormErrors();
        $announcement = Announcement::where('title', '维护通知')->firstOrFail();
        $this->assertSame('明天恢复。', $announcement->body);
        $this->getJson('/api/v1/announcements?language=en')->assertOk()
            ->assertJsonPath('data.0.title', 'Announcement')->assertJsonPath('data.0.body', null)
            ->assertJsonPath('data.0.translation_pending', true);
        $this->getJson('/api/v1/announcements?language=zh-CN')->assertOk()
            ->assertJsonPath('data.0.title', '维护通知')->assertJsonPath('data.0.translation_pending', false);
        foreach (['title', 'body'] as $field) {
            $key = $announcement->contentKey($field);
            Queue::assertPushedOn(TranslateContent::ANNOUNCEMENTS_QUEUE, TranslateContent::class,
                fn (TranslateContent $job) => $job->key === $key && $job->language === 'en');
            app()->call([new TranslateContent($key, 'en', ContentSource::findOrFail($key)->version), 'handle']);
        }

        $this->getJson('/api/v1/announcements?language=en')->assertOk()
            ->assertJsonPath('data.0.title', 'Maintenance notice')->assertJsonPath('data.0.body_html', '<p>Back tomorrow.</p>')
            ->assertJsonPath('data.0.translation_pending', false);
        $this->withToken(User::factory()->create()->issueApiToken())->getJson('/api/v1/member/announcements?language=en')
            ->assertOk()->assertJsonPath('data.0.title', 'Maintenance notice');
    }

    public function test_guest_support_records_anonymous_handoff_and_link_click(): void
    {
        config(['content-ai.endpoint' => null, 'content-ai.model' => null]);
        app(ContentCatalog::class)->publish('support.handoff_url', 'https://example.test/help');
        $session = (string) Str::uuid();
        $result = $this->postJson('/api/v1/support/guest', ['session_id' => $session, 'message' => '我要转人工'])
            ->assertOk()->assertJsonPath('data.handoff_url', 'https://example.test/help');
        $exchangeId = $result->json('data.exchange_id');
        $this->assertDatabaseHas('support_conversations', ['guest_id' => $session, 'user_id' => null]);
        $this->assertDatabaseHas('support_exchanges', ['id' => $exchangeId, 'state' => 'handoff', 'handoff_reason' => 'requested']);
        $this->postJson("/api/v1/support/guest/handoff/{$exchangeId}", ['session_id' => (string) Str::uuid()])->assertNotFound();
        $this->postJson("/api/v1/support/guest/handoff/{$exchangeId}", ['session_id' => $session])->assertOk();
        $this->assertNotNull(SupportExchange::findOrFail($exchangeId)->handoff_clicked_at);
    }

    public function test_administrator_can_open_the_content_and_support_lists_and_settings(): void
    {
        $this->actingAs(Administrator::create([
            'name' => 'Editor', 'email' => 'editor@example.test', 'password' => 'content-test-password',
        ]), 'admin');
        Announcement::create(['title' => '首页公告', 'body' => '正文', 'published_at' => now()]);
        $conversation = SupportConversation::create(['guest_id' => (string) Str::uuid()]);
        $conversation->exchanges()->create([
            'question' => '如何提交？', 'request_id' => (string) Str::uuid(), 'state' => 'handoff',
            'language' => 'zh-CN', 'answer' => '人工客服', 'answered_at' => now(), 'handoff_reason' => 'requested',
        ]);
        $member = User::factory()->create(['phone' => '+6581234567']);
        $memberConversation = SupportConversation::create(['user_id' => $member->id]);
        $memberConversation->exchanges()->create([
            'question' => '会员咨询内容', 'request_id' => (string) Str::uuid(), 'state' => 'processing', 'language' => 'zh-CN',
        ]);

        $this->get('/admin/announcements')->assertOk()->assertSee('首页公告')->assertSee('/admin/announcements/create');
        $this->get('/admin/language-entries?filters[language][value]=en&search=pack.home')->assertOk()
            ->assertSee('简体中文');
        $this->get('/admin/language-entries/pack.home/edit?language=en')->assertOk();
        $this->get('/admin/language-entries/pack.home/edit?language=unrecognized')->assertNotFound();
        $this->get('/admin/support-conversations')->assertOk()->assertSee('如何提交？');
        $this->get('/admin/support-settings')->assertOk()->assertSee('外部人工客服链接');

        $this->get('/admin/announcements/create')->assertOk();
        Livewire::test(CreateAnnouncement::class)
            ->fillForm(['title' => '即时发布', 'body' => '<p onclick="alert(1)"><strong>正文</strong></p>'])
            ->call('create')->assertHasNoFormErrors();
        $announcement = Announcement::where('title', '即时发布')->firstOrFail();
        $this->assertNotNull($announcement->published_at);
        $this->assertSame('<p><strong>正文</strong></p>', $announcement->body);
        $this->get('/admin/announcements')->assertOk()->assertSee('/admin/announcements/'.$announcement->getRouteKey().'/edit');
        $this->get('/admin/announcements/'.$announcement->getRouteKey().'/edit')->assertOk();
        $this->getJson('/api/v1/announcements')
            ->assertJsonFragment(['id' => $announcement->id, 'body_html' => '<p><strong>正文</strong></p>']);

        Livewire::test(EditLanguageEntry::class, ['record' => 'pack.home'])
            ->fillForm(['text' => '<p><strong>Start</strong></p>'])
            ->call('save')->assertHasNoFormErrors();
        $this->getJson('/api/v1/languages/en/pack')->assertJsonPath('data.messages.home', 'Start');

        Livewire::test(ListSupportConversations::class)
            ->filterTable('state', 'handoff')
            ->searchTable('如何提交')
            ->assertCanSeeTableRecords([$conversation]);
        $guestUrl = '/admin/support-conversations/'.$conversation->id;
        $memberUrl = '/admin/support-conversations/'.$memberConversation->id;
        $this->get('/admin/support-conversations')->assertOk()->assertSee($guestUrl);
        $response = $this->get($guestUrl)->assertOk()->assertSee('对话联系人')
            ->assertSee('访客编号')->assertSee($conversation->guest_id)->assertSee('2 条消息')->assertSee($memberUrl);
        $this->get($memberUrl)->assertOk()->assertSee('会员账号')->assertSee('+6581234567')
            ->assertSee('1 条消息')->assertSee('会员咨询内容')->assertSee($guestUrl)
            ->assertSee('/admin/members/'.$member->id)->assertDontSee('tableSearch=');
        $transcript = $response->getContent();
        $this->assertStringContainsString('ops-conversation-message is-visitor', $transcript);
        $this->assertStringContainsString('ops-conversation-message is-reply', $transcript);
        $this->assertStringContainsString('系统 · 转人工', $transcript);
        $this->assertStringContainsString('访客要求人工客服', $transcript);
        $response->assertSeeInOrder(['ops-conversation-message is-visitor', '如何提交？', 'ops-conversation-message is-reply', '系统 · 转人工']);
    }
}

<?php

use App\Models\ContentSource;
use App\Models\HelpArticle;
use App\Services\ContentCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $titles = [
            'about' => ['关于我们', 'About us'],
            'rental-terms' => ['租赁条款', 'Rental terms'],
            'account-registration' => ['账号注册教程', 'Account registration guide'],
        ];
        $registration = [
            <<<'MARKDOWN'
            1. 打开该游戏的官方客户端或官网，找到账号注册入口。
            2. 按提示完成注册和验证。如申请要求指定区服，请选择对应区服。
            3. 登录确认账号可用，记下游戏账号或用户 ID，再返回填写出租申请。
            MARKDOWN,
            <<<'MARKDOWN'
            1. Open the official game client or website and find the account registration page.
            2. Follow the registration and verification steps. Choose the required server if the application specifies one.
            3. Sign in to confirm the account works, note its username or user ID, and return to the rental application.
            MARKDOWN,
        ];

        DB::transaction(function () use ($titles, $registration): void {
            foreach (HelpArticle::SITE_ARTICLES as $slug => $site) {
                $source = ContentSource::query()->findOrFail($site['body_key']);
                $this->publishArticle($slug, $site['type'], $titles[$slug], [$source->source_text]);
            }

            $body = array_map(fn (string $markdown): string => HelpArticle::bodyForStorage(Str::markdown($markdown)),
                $registration);
            $this->publishArticle('account-registration', HelpArticle::REGISTRATION_TUTORIAL, $titles['account-registration'], $body);
        }, 3);
    }

    private function publishArticle(string $slug, string $type, array $titles, array $bodies): void
    {
        $article = HelpArticle::query()->firstOrCreate(['slug' => $slug], [
            'type' => $type,
            'title' => $titles[0],
            'body' => $bodies[0],
            'published' => true,
        ]);

        if (! $article->wasRecentlyCreated) {
            return;
        }

        $this->publish($article->contentKey('title'), $titles);
        // Existing site bodies remain on their original content keys and versions.
        if (count($bodies) === 2) {
            $this->publish($article->contentKey('body'), $bodies);
        }
    }

    private function publish(string $key, array $copy): void
    {
        $source = app(ContentCatalog::class)->publish($key, $copy[0]);
        DB::table('content_translations')->updateOrInsert(
            ['content_key' => $key, 'language_code' => 'en'],
            ['translation' => $copy[1], 'source_version' => $source->version, 'status' => 'translated', 'updated_at' => now(), 'created_at' => now()],
        );
    }

    public function down(): void
    {
        // Leave editor-managed articles and existing order terms intact.
    }
};

<?php

use App\Models\HelpArticle;
use App\Services\ContentCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $chinese = <<<'MARKDOWN'
        1. **开启两步验证。** 登录出租申请里填写的 Gmail 账号，在「安全性与登录」中开启「两步验证」。 [Google 安全设置](https://myaccount.google.com/security)
        2. **生成密码。** 打开应用专用密码页面，输入名称 **3652AI**，点击「创建」，复制生成的 **16 位密码**。 [Google 应用专用密码](https://myaccount.google.com/apppasswords)
        3. **填写密码。** 返回出租申请，将生成的密码粘贴到 Gmail 地址下方的「应用专用密码」栏，再提交申请。
        MARKDOWN;
        $english = <<<'MARKDOWN'
        1. **Turn on 2-Step Verification.** Sign in with the Gmail account used in your rental application, then enable 2-Step Verification in Security & sign-in. [Google security settings](https://myaccount.google.com/security)
        2. **Create an app password.** Open App passwords, enter **3652AI** as the name, select Create, and copy the **16-character password**. [Google App passwords](https://myaccount.google.com/apppasswords)
        3. **Enter the password.** Return to the rental application, paste the generated password into the App password field under your Gmail address, and submit.
        MARKDOWN;
        $render = fn (string $body): string => HelpArticle::bodyForStorage(Str::markdown($body, [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]));

        DB::transaction(function () use ($chinese, $english, $render): void {
            $article = HelpArticle::query()->firstOrCreate(['slug' => 'google-app-password'], [
                'type' => HelpArticle::HELP_CENTER,
                'sort_order' => 60,
                'published' => true,
                'title' => '如何获取 Google 应用专用密码',
                'body' => $render($chinese),
            ]);
            if (! $article->wasRecentlyCreated) {
                return;
            }

            $catalog = app(ContentCatalog::class);
            foreach (['title' => 'How to get a Google app password', 'body' => $render($english)] as $field => $translation) {
                $key = $article->contentKey($field);
                $source = $catalog->publish($key, $article->{$field});
                DB::table('content_translations')->updateOrInsert(
                    ['content_key' => $key, 'language_code' => 'en'],
                    ['translation' => $translation, 'source_version' => $source->version, 'status' => 'translated', 'updated_at' => now(), 'created_at' => now()],
                );
            }
        }, 3);
    }

    public function down(): void
    {
        // Keep articles that administrators can edit independently after publication.
    }
};

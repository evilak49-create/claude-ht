<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const DEFAULTS = [
        'support.ai_enabled' => ['1', null],
        'support.ai_rules' => ['', null],
        'support.handoff_url' => ['', null],
        'support.handoff_message' => ['这条问题需要人工客服协助。', 'A human support agent can help with this question.'],
        'support.handoff_label' => ['联系人工客服', 'Contact human support'],
    ];

    private const ANNOUNCEMENT_COPY = [
        'announcements.hide' => ['不再显示', 'Don’t show again'],
        'announcements.saveFailure' => ['保存失败，请重试。', 'Could not save your preference. Try again.'],
    ];

    public function up(): void
    {
        $timestamps = ['created_at' => now(), 'updated_at' => now()];
        foreach (self::DEFAULTS as $key => [$source, $english]) {
            DB::table('content_sources')->insertOrIgnore(['key' => $key, 'source_text' => $source, 'version' => 1] + $timestamps);
            if ($english !== null) {
                DB::table('content_translations')->insertOrIgnore([
                    'content_key' => $key, 'language_code' => 'en', 'source_version' => 1,
                    'status' => 'translated', 'translation' => $english,
                ] + $timestamps);
            }
        }
        foreach (['zh-CN', 'en'] as $index => $code) {
            $language = DB::table('content_languages')->where('code', $code)->first();
            $pack = json_decode($language->pack, true, flags: JSON_THROW_ON_ERROR);
            $pack += array_map(fn (array $pair): string => $pair[$index], self::ANNOUNCEMENT_COPY);
            DB::table('content_languages')->where('code', $code)->update([
                'pack' => json_encode($pack, JSON_THROW_ON_ERROR),
                'pack_version' => $language->pack_version + 1,
                'updated_at' => now(),
            ]);
            if ($index === 0) {
                foreach (array_keys(self::ANNOUNCEMENT_COPY) as $key) {
                    DB::table('content_sources')->insertOrIgnore([
                        'key' => 'pack.'.$key, 'source_text' => $pack[$key], 'version' => 1,
                    ] + $timestamps);
                }
            }
        }
    }

    public function down(): void
    {
        DB::table('content_sources')->whereIn('key', array_keys(self::DEFAULTS))->delete();
    }
};

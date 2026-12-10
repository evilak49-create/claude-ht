<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const LANGUAGES = ['zh-CN', 'en', 'es', 'fr', 'pt', 'ar', 'id', 'hi', 'bn', 'ur'];

    public function up(): void
    {
        $source = json_decode(file_get_contents(database_path('data/interface-copy/source.json')), true, flags: JSON_THROW_ON_ERROR);
        $english = array_map(fn (array $pair) => $pair[1], $source);

        DB::transaction(function () use ($source, $english): void {
            $now = now();
            $languages = DB::table('content_languages')->whereIn('code', self::LANGUAGES)
                ->orderBy('code')->lockForUpdate()->get()->keyBy('code');

            foreach (self::LANGUAGES as $code) {
                $language = $languages->get($code);
                if ($language === null) {
                    continue;
                }
                $pack = json_decode($language->pack, true, flags: JSON_THROW_ON_ERROR);
                $seed = match ($code) {
                    'zh-CN' => array_map(fn (array $pair) => $pair[0], $source),
                    'en' => $english,
                    default => json_decode(file_get_contents(database_path("data/interface-copy/{$code}.json")), true, flags: JSON_THROW_ON_ERROR),
                };
                $updated = $pack;
                foreach ($seed as $key => $text) {
                    $current = $pack[$key] ?? null;
                    if (blank($current) || (! in_array($code, ['zh-CN', 'en'], true) && $current === $english[$key])) {
                        $updated[$key] = $text;
                    }
                }
                if ($updated !== $pack) {
                    DB::table('content_languages')->where('code', $code)->update([
                        'pack' => json_encode($updated, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                        'pack_version' => $language->pack_version + 1,
                        'updated_at' => $now,
                    ]);
                }
                if ($code === 'zh-CN') {
                    $records = [];
                    foreach (array_keys($source) as $key) {
                        $records[] = ['key' => 'pack.'.$key, 'source_text' => $updated[$key], 'version' => 1,
                            'created_at' => $now, 'updated_at' => $now];
                    }
                    foreach (array_chunk($records, 100) as $batch) {
                        DB::table('content_sources')->insertOrIgnore($batch);
                    }
                }
            }
        }, 3);
    }

    public function down(): void
    {
        // Retain published translations and administrator edits.
    }
};

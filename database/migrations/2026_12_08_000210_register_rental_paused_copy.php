<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const KEY = 'rental.paused';

    private const TRANSLATIONS = [
        'zh-CN' => '暂停中', 'en' => 'Paused', 'hi' => 'रुका हुआ', 'es' => 'En pausa',
        'ar' => 'متوقف مؤقتًا', 'fr' => 'En pause', 'bn' => 'স্থগিত', 'pt' => 'Pausado',
        'id' => 'Dijeda', 'ur' => 'عارضی طور پر معطل',
    ];

    public function up(): void
    {
        $now = now();
        foreach (self::TRANSLATIONS as $code => $text) {
            $query = DB::table('content_languages')->where('code', $code);
            $language = $query->first();
            if ($language === null) {
                continue;
            }
            $pack = json_decode($language->pack, true, flags: JSON_THROW_ON_ERROR);
            if (! array_key_exists(self::KEY, $pack)) {
                $pack[self::KEY] = $text;
                $query->update(['pack' => json_encode($pack, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'pack_version' => $language->pack_version + 1, 'updated_at' => $now]);
            }
            if ($code === 'zh-CN') {
                DB::table('content_sources')->insertOrIgnore([
                    'key' => 'pack.'.self::KEY, 'source_text' => $pack[self::KEY], 'version' => 1,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        // Keep wording that may have been edited in the admin panel.
    }
};

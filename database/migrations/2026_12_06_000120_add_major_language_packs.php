<?php

use App\Services\FrontendCopy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const LANGUAGES = [
        'hi' => 'हिन्दी',
        'es' => 'Español',
        'ar' => 'العربية',
        'fr' => 'Français',
        'bn' => 'বাংলা',
        'pt' => 'Português',
        'id' => 'Bahasa Indonesia',
        'ur' => 'اردو',
    ];

    public function up(): void
    {
        DB::transaction(function (): void {
            $source = DB::table('content_languages')->where('code', 'zh-CN')->lockForUpdate()->value('pack');
            $sourcePack = json_decode($source, true, flags: JSON_THROW_ON_ERROR);
            $now = now();
            $sortOrder = 20;

            foreach (self::LANGUAGES as $code => $label) {
                $translations = json_decode(
                    file_get_contents(database_path("data/frontend-locales/{$code}.json")),
                    true,
                    flags: JSON_THROW_ON_ERROR,
                );
                $translations = array_filter($translations, fn (string $text, string $key): bool =>
                    isset($sourcePack[$key]) && FrontendCopy::preservesPlaceholders($sourcePack[$key], $text),
                    ARRAY_FILTER_USE_BOTH,
                );

                $query = DB::table('content_languages')->where('code', $code);
                $language = $query->lockForUpdate()->first();
                if ($language === null) {
                    DB::table('content_languages')->insert([
                        'code' => $code,
                        'label' => $label,
                        'enabled' => true,
                        'sort_order' => $sortOrder,
                        'pack' => json_encode($translations, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                        'pack_version' => 1,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                } else {
                    $pack = json_decode($language->pack, true, flags: JSON_THROW_ON_ERROR);
                    $merged = $pack + $translations;
                    if ($merged !== $pack) {
                        $query->update([
                            'pack' => json_encode($merged, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                            'pack_version' => $language->pack_version + 1,
                            'updated_at' => $now,
                        ]);
                    }
                }

                $sortOrder += 10;
            }
        }, 3);
    }

    public function down(): void
    {
        // Keep language packs and any subsequent edits made in the admin panel.
    }
};

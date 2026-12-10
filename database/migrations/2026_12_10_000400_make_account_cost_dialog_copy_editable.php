<?php

use App\Models\ContentLanguage;
use App\Models\ContentSource;
use App\Services\ContentCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $key = 'rental.accountCostTitle';
            $languages = ContentLanguage::query()->orderBy('code')->lockForUpdate()->get()->keyBy('code');
            $default = $languages->get(ContentCatalog::DEFAULT_LANGUAGE);
            $source = ContentSource::query()->firstOrCreate(['key' => 'pack.'.$key], [
                'source_text' => $default?->pack['cost'] ?? '账号成本',
                'version' => 1,
            ]);

            foreach ($languages as $language) {
                $pack = $language->pack;
                $title = $language->code === ContentCatalog::DEFAULT_LANGUAGE ? $source->source_text : ($pack['cost'] ?? null);
                if (isset($pack[$key]) || blank($title)) {
                    continue;
                }

                $pack[$key] = $title;
                $language->update(['pack' => $pack, 'pack_version' => $language->pack_version + 1]);
                if ($language->code !== ContentCatalog::DEFAULT_LANGUAGE) {
                    DB::table('content_translations')->insertOrIgnore([
                        'content_key' => $source->key,
                        'language_code' => $language->code,
                        'translation' => $title,
                        'source_version' => $source->version,
                        'status' => 'translated',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        }, 3);
    }

    public function down(): void
    {
        // Preserve administrator changes to the dialog copy.
    }
};

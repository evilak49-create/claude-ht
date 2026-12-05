<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $orderCopy = [
            'common.copyOrderNumber',
            'common.orderNumberCopied',
            'common.searchOrderNumber',
            'common.orderNotFound',
        ];
        $copy = array_intersect_key(json_decode(file_get_contents(database_path('data/frontend-copy.json')), true, flags: JSON_THROW_ON_ERROR), array_flip($orderCopy));
        $now = now();

        foreach ($copy as $key => [$source]) {
            DB::table('content_sources')->insertOrIgnore([
                'key' => "pack.$key", 'source_text' => $source, 'version' => 1,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        foreach (['zh-CN', 'en'] as $index => $code) {
            $language = DB::table('content_languages')->where('code', $code)->first();
            if (! $language) {
                continue;
            }
            $pack = json_decode($language->pack, true, flags: JSON_THROW_ON_ERROR);
            $updated = $pack + array_map(fn (array $pair) => $pair[$index], $copy);
            if ($pack !== $updated) {
                DB::table('content_languages')->where('code', $code)->update([
                    'pack' => json_encode($updated, JSON_THROW_ON_ERROR),
                    'pack_version' => $language->pack_version + 1,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        // Keep any translations maintained in the admin panel.
    }
};

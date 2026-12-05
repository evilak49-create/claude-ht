<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $key = 'api.retryAfterSeconds';
        $copy = json_decode(file_get_contents(database_path('data/frontend-copy.json')), true, flags: JSON_THROW_ON_ERROR)[$key];
        DB::table('content_sources')->insertOrIgnore([
            'key' => "pack.$key", 'source_text' => $copy[0], 'version' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach (['zh-CN', 'en'] as $index => $code) {
            $language = DB::table('content_languages')->where('code', $code)->first();
            if (! $language) {
                continue;
            }
            $pack = json_decode($language->pack, true, flags: JSON_THROW_ON_ERROR);
            if (! array_key_exists($key, $pack)) {
                DB::table('content_languages')->where('code', $code)->update([
                    'pack' => json_encode($pack + [$key => $copy[$index]], JSON_THROW_ON_ERROR),
                    'pack_version' => $language->pack_version + 1,
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        // Keep translations edited in the admin panel.
    }
};

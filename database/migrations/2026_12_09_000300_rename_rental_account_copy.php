<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const PACK_KEYS = [
        'projects', 'homepage.noRentalProjectsToDisplay', 'rental.browseRentalAccounts',
        'account.renthubGivesMembersAnOverviewOfAccountRentals',
    ];

    public function up(): void
    {
        $seed = json_decode(file_get_contents(database_path('data/frontend-copy.json')), true, flags: JSON_THROW_ON_ERROR);
        $chinese = array_map(fn (array $pair): string => $pair[0], $seed);
        $english = array_map(fn (array $pair): string => $pair[1], $seed);
        foreach (DB::table('content_languages')->get() as $language) {
            $copy = match ($language->code) {
                'zh-CN' => $chinese,
                'en' => $english,
                default => $this->readLocale($language->code),
            };

            $pack = json_decode($language->pack, true, flags: JSON_THROW_ON_ERROR);
            $updated = array_replace($pack, array_intersect_key($copy, array_flip(self::PACK_KEYS)));
            if ($updated !== $pack) {
                DB::table('content_languages')->where('code', $language->code)->update([
                    'pack' => json_encode($updated, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'pack_version' => $language->pack_version + 1, 'updated_at' => now(),
                ]);
            }
        }

        foreach (self::PACK_KEYS as $key) {
            $this->updateSource('pack.'.$key, $chinese[$key]);
        }

        foreach (['about.body', 'help.rental.body'] as $key) {
            $source = DB::table('content_sources')->where('key', $key)->first();
            if ($source !== null) {
                $this->updateSource($key, $this->replaceWording($source->source_text ?? ''));
            }
        }

        $article = DB::table('help_articles')->where('slug', 'rental')->first();
        if ($article !== null) {
            $body = $this->replaceWording($article->body);
            if ($body !== $article->body) {
                DB::table('help_articles')->where('id', $article->id)->update(['body' => $body, 'updated_at' => now()]);
            }
        }
    }

    private function readLocale(string $code): array
    {
        if (! in_array($code, ['ar', 'bn', 'es', 'fr', 'hi', 'id', 'pt', 'ur'], true)) {
            return [];
        }

        return json_decode(file_get_contents(database_path("data/frontend-locales/{$code}.json")), true, flags: JSON_THROW_ON_ERROR);
    }

    private function updateSource(string $key, string $text): void
    {
        $entry = DB::table('content_sources')->where('key', $key)->first();
        if ($entry === null) {
            DB::table('content_sources')->insert([
                'key' => $key, 'source_text' => $text, 'version' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return;
        }
        if ($entry->source_text === $text) {
            return;
        }

        $version = $entry->version + 1;
        DB::table('content_sources')->where('key', $key)->update([
            'source_text' => $text, 'version' => $version, 'updated_at' => now(),
        ]);
        DB::table('content_translations')->where('content_key', $key)->where('source_version', $entry->version)
            ->get()->each(function (object $translation) use ($key, $version): void {
                $text = $translation->translation;
                DB::table('content_translations')->where('content_key', $key)->where('language_code', $translation->language_code)
                    ->update([
                        'translation' => $text === null ? null : $this->replaceWording($text),
                        'source_version' => $version, 'updated_at' => now(),
                    ]);
            });
    }

    private function replaceWording(string $text): string
    {
        return strtr($text, [
            '选择出租项目' => '选择要出租的账号', '出租项目' => '出租账号',
            'Choose a project on Home, fill in the account details' => 'Choose an account type on Home, fill in the account details',
            'Rental projects use monthly contracts' => 'Account rentals use monthly contracts',
        ]);
    }

    public function down(): void
    {
        // Keep published copy and any edits made after this migration.
    }
};

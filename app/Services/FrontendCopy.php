<?php

namespace App\Services;

use App\Models\ContentLanguage;
use App\Models\ContentSource;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FrontendCopy
{
    public const PACK_PREFIX = 'pack.';

    public function __construct(private readonly ContentCatalog $catalog) {}

    public function values(ContentSource $record): array
    {
        if ($this->isPack($record)) {
            $key = substr($record->key, strlen(self::PACK_PREFIX));

            return ContentLanguage::query()->get()->mapWithKeys(fn (ContentLanguage $language) => [
                $language->code => $language->pack[$key] ?? '',
            ])->all();
        }

        return DB::table('content_translations')->where('content_key', $record->key)
            ->where(fn ($query) => $query->where('status', 'manual')->orWhere(fn ($query) =>
                $query->where('source_version', $record->version)->where('status', 'translated')))
            ->pluck('translation', 'language_code')->all();
    }

    public function save(ContentSource $record, ?string $text, array $translations): ContentSource
    {
        if ($this->isPack($record) && ! self::preservesPlaceholders($record->source_text, (string) $text)) {
            throw ValidationException::withMessages(['source_text' => '请保留简体中文文案中的占位符。']);
        }
        foreach ($translations as $language => $value) {
            if (filled($value) && ! self::preservesPlaceholders((string) $text, $value)) {
                throw ValidationException::withMessages(['translations.'.$language => '译文必须保留简体中文中的占位符。']);
            }
        }
        return DB::transaction(function () use ($record, $text, $translations) {
            if ($this->isPack($record)) {
                return $this->savePack($record, (string) $text, $translations);
            }

            $record = ContentSource::query()->lockForUpdate()->findOrFail($record->key);
            $previous = $this->values($record);
            $saved = $this->catalog->publish($record->key, $text, retryMissingTranslations: true);
            foreach ($this->catalog->languages() as $language) {
                $code = $language->code;
                $value = trim($translations[$code] ?? '');
                if ($code === ContentCatalog::DEFAULT_LANGUAGE || ! array_key_exists($code, $translations) ||
                    $value === ($previous[$code] ?? '')) {
                    continue;
                }
                $key = ['content_key' => $saved->key, 'language_code' => $code];
                DB::table('content_translations')->upsert([$key + [
                    'source_version' => $saved->version, 'status' => $value === '' ? 'pending' : 'manual',
                    'translation' => $value === '' ? null : $value, 'created_at' => now(), 'updated_at' => now(),
                ]], ['content_key', 'language_code'], ['source_version', 'status', 'translation', 'updated_at']);
                if ($value === '') {
                    $this->catalog->queueTranslation($saved, $code);
                }
            }

            return $saved;
        }, 3);
    }

    public function saveLinkedPack(ContentSource $record, string $code, string $text): ContentSource
    {
        return DB::transaction(function () use ($record, $code, $text): ContentSource {
            $languages = ContentLanguage::query()->orderBy('code')->lockForUpdate()->get()->keyBy('code');
            $language = $languages->get($code);
            $record = ContentSource::query()->lockForUpdate()->findOrFail($record->key);
            abort_unless($language && $this->isPack($record), 404);

            if (blank($text) || ! self::preservesPlaceholders($record->source_text, $text)) {
                throw ValidationException::withMessages(['data.text' => '请填写文案，并保留原文中的占位符。']);
            }

            $key = substr($record->key, strlen(self::PACK_PREFIX));
            $pack = $language->pack;
            if (($pack[$key] ?? null) !== $text) {
                $pack[$key] = $text;
                $language->update(['pack' => $pack, 'pack_version' => $language->pack_version + 1]);
                if ($code === ContentCatalog::DEFAULT_LANGUAGE) {
                    ContentLanguage::query()->whereKeyNot($code)->increment('pack_version');
                }

                $record->update([
                    'source_text' => $code === ContentCatalog::DEFAULT_LANGUAGE ? $text : $record->source_text,
                    'version' => $record->version + 1,
                    'pack_source_locale' => $code,
                    'pack_source_text' => $text,
                ]);
            }

            if ($record->pack_source_locale !== null) {
                foreach ($languages as $target) {
                    $this->catalog->queueTranslation($record, $target->code);
                }
            }

            return $record;
        }, 3);
    }

    public static function preservesPlaceholders(string $source, string $translation): bool
    {
        $pattern = '/\{\{?[a-zA-Z_][a-zA-Z_0-9]*\}\}?|%(?:\d+\$)?[sdif]/';
        preg_match_all($pattern, $source, $sourceMatches);
        preg_match_all($pattern, $translation, $translationMatches);
        sort($sourceMatches[0]);
        sort($translationMatches[0]);

        return $sourceMatches[0] === $translationMatches[0];
    }

    public static function seededTranslation(string $language, string $key): ?string
    {
        static $packs = [];
        static $interface = [];
        if (! isset($packs[$language])) {
            $path = $language === 'en' ? database_path('data/frontend-copy.json') : database_path("data/frontend-locales/{$language}.json");
            $packs[$language] = is_file($path) ? json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR) : [];
            $filename = $language === 'en' ? 'source' : $language;
            $path = database_path("data/interface-copy/{$filename}.json");
            $interface[$language] = is_file($path) ? json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR) : [];
        }

        return $language === 'en'
            ? ($interface[$language][$key][1] ?? $packs[$language][$key][1] ?? null)
            : ($interface[$language][$key] ?? $packs[$language][$key] ?? null);
    }

    private function isPack(ContentSource $record): bool
    {
        return str_starts_with($record->key, self::PACK_PREFIX);
    }

    private function savePack(ContentSource $record, string $text, array $translations): ContentSource
    {
        $key = substr($record->key, strlen(self::PACK_PREFIX));
        $languages = ContentLanguage::query()->orderBy('code')->lockForUpdate()->get();
        $record = ContentSource::query()->lockForUpdate()->findOrFail($record->key);
        $texts = [ContentCatalog::DEFAULT_LANGUAGE => $text] + $translations;
        $sourceChanged = $record->source_text !== $text;

        foreach ($languages as $language) {
            if (! array_key_exists($language->code, $texts)) {
                if ($sourceChanged) {
                    $language->increment('pack_version');
                }
                continue;
            }
            $pack = $language->pack;
            $value = $texts[$language->code] ?? '';
            if (trim($value) === '') {
                unset($pack[$key]);
            } else {
                $pack[$key] = $value;
            }
            if ($pack !== $language->pack || ($sourceChanged && $language->code !== ContentCatalog::DEFAULT_LANGUAGE)) {
                if ($pack !== $language->pack && $language->code !== ContentCatalog::DEFAULT_LANGUAGE) {
                    $this->savePackOverride($record, $language->code, $pack[$key] ?? null);
                }
                $language->update(['pack' => $pack, 'pack_version' => $language->pack_version + 1]);
            }
        }

        return $this->catalog->publish($record->key, $text, retryMissingTranslations: true);
    }

    private function savePackOverride(ContentSource $source, string $language, ?string $translation): void
    {
        $key = ['content_key' => $source->key, 'language_code' => $language];
        if ($translation === null) {
            DB::table('content_translations')->where($key)->delete();

            return;
        }

        DB::table('content_translations')->upsert([$key + [
            'source_version' => $source->version, 'status' => 'manual', 'translation' => $translation,
            'created_at' => now(), 'updated_at' => now(),
        ]], ['content_key', 'language_code'], ['source_version', 'status', 'translation', 'updated_at']);
    }
}

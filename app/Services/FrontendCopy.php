<?php

namespace App\Services;

use App\Models\ContentLanguage;
use App\Models\ContentSource;
use App\Models\HelpArticle;
use App\Models\InvestmentProject;
use App\Models\RentalProject;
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

            return $this->catalog->languages()->mapWithKeys(fn (ContentLanguage $language) => [
                $language->code => $language->pack[$key] ?? '',
            ])->all();
        }

        return DB::table('content_translations')->where('content_key', $record->key)
            ->where('source_version', $record->version)->where('status', 'translated')
            ->pluck('translation', 'language_code')->all();
    }

    public function save(ContentSource $record, ?string $text, array $translations): ContentSource
    {
        return DB::transaction(function () use ($record, $text, $translations) {
            if ($this->isPack($record)) {
                return $this->savePack($record, (string) $text, $translations);
            }

            $record = ContentSource::query()->lockForUpdate()->findOrFail($record->key);
            $previous = $this->values($record);
            $this->syncEntity($record->key, trim($text ?? ''));
            $saved = $this->catalog->publish($record->key, $text);
            foreach ($this->catalog->languages() as $language) {
                $code = $language->code;
                $value = trim($translations[$code] ?? '');
                if ($code === ContentCatalog::DEFAULT_LANGUAGE || ! array_key_exists($code, $translations) ||
                    $value === ($previous[$code] ?? '')) {
                    continue;
                }
                $key = ['content_key' => $saved->key, 'language_code' => $code];
                if ($value === '') {
                    DB::table('content_translations')->where($key)->delete();
                    $this->catalog->queueTranslation($saved, $code);
                } else {
                    DB::table('content_translations')->upsert([$key + [
                        'source_version' => $saved->version, 'status' => 'translated', 'translation' => $value,
                        'created_at' => now(), 'updated_at' => now(),
                    ]], ['content_key', 'language_code'], ['source_version', 'status', 'translation', 'updated_at']);
                }
            }

            return $saved;
        }, 3);
    }

    public function syncPackIndex(ContentLanguage $language): void
    {
        if ($language->code !== ContentCatalog::DEFAULT_LANGUAGE) {
            return;
        }

        foreach (ContentSource::query()->where('key', 'like', self::PACK_PREFIX.'%')->cursor() as $record) {
            $key = substr($record->key, strlen(self::PACK_PREFIX));
            $value = $language->pack[$key] ?? null;
            if ($value !== null && $value !== $record->source_text) {
                $record->update(['source_text' => $value, 'version' => $record->version + 1]);
            }
        }
    }

    private function isPack(ContentSource $record): bool
    {
        return str_starts_with($record->key, self::PACK_PREFIX);
    }

    private function savePack(ContentSource $record, string $text, array $translations): ContentSource
    {
        $key = substr($record->key, strlen(self::PACK_PREFIX));
        $languages = ContentLanguage::query()->where('enabled', true)->orderBy('code')->lockForUpdate()->get();
        $texts = [ContentCatalog::DEFAULT_LANGUAGE => $text] + $translations;

        foreach ($languages as $language) {
            if (! array_key_exists($language->code, $texts)) {
                continue;
            }
            $pack = $language->pack;
            $value = trim($texts[$language->code]);
            if ($value === '') {
                unset($pack[$key]);
            } else {
                $pack[$key] = $value;
            }
            if ($pack !== $language->pack) {
                $language->update(['pack' => $pack, 'pack_version' => $language->pack_version + 1]);
            }
        }

        $record = ContentSource::query()->lockForUpdate()->findOrFail($record->key);
        if ($record->source_text !== trim($text)) {
            $record->update(['source_text' => trim($text), 'version' => $record->version + 1]);
        }

        return $record;
    }

    private function syncEntity(string $key, string $text): void
    {
        if (preg_match('/^help\.([a-z0-9-]+)\.(title|body)$/D', $key, $matches)) {
            HelpArticle::query()->where('slug', $matches[1])->lockForUpdate()->firstOrFail()->update([$matches[2] => $text]);
        } elseif (preg_match('/^investment_projects\.(\d+)\.name$/D', $key, $matches)) {
            InvestmentProject::query()->lockForUpdate()->findOrFail($matches[1])->update(['name' => $text]);
        } elseif (preg_match('/^rental_projects\.(\d+)\.(name|fields\.([a-z0-9_]+))$/D', $key, $matches)) {
            $project = RentalProject::query()->lockForUpdate()->findOrFail($matches[1]);
            if ($matches[2] === 'name') {
                $project->update(['name' => $text]);

                return;
            }
            $fields = $project->application_fields;
            $index = array_search($matches[3], array_column($fields, 'key'), true);
            if ($index === false) {
                throw ValidationException::withMessages(['source_text' => '该申请字段已移除。']);
            }
            // Application fields are row-ordered JSON arrays.
            $fields[$index]['label'] = $text;
            $project->update(['application_fields' => $fields]);
        }
    }
}

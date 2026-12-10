<?php

namespace App\Services;

use App\Jobs\TranslateContent;
use App\Models\ContentLanguage;
use App\Models\ContentSource;
use App\Models\HelpArticle;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ContentCatalog
{
    public const DEFAULT_LANGUAGE = 'zh-CN';

    public const DEFAULT_TAGLINE = '出租你的AI账号，每月获超50%的收益';

    public const SITE_KEYS = ['home.tagline', 'rental.terms', 'about.body', 'support.name', 'support.greeting'];

    public const RICH_SITE_KEYS = ['rental.terms', 'about.body'];

    public const SUPPORT_COPY = ['support.handoff_message', 'support.handoff_label'];

    public const SETTINGS = ['support.avatar_url', 'help.payout_slug', 'support.ai_enabled', 'support.ai_rules', 'support.handoff_url'];

    public function languages(): Collection
    {
        return ContentLanguage::query()->where('enabled', true)->orderBy('sort_order')->orderBy('code')->get();
    }

    public function language(?string $code): string
    {
        if ($code === null || $code === '' || $code === 'zh' || strcasecmp($code, self::DEFAULT_LANGUAGE) === 0) {
            return self::DEFAULT_LANGUAGE;
        }

        return ContentLanguage::query()->where('enabled', true)->whereRaw('lower(code) = ?', [strtolower($code)])
            ->value('code') ?? throw ValidationException::withMessages(['language' => '该语言尚未启用。']);
    }

    public function text(string $key, string $language, ?string $fallback = null): array
    {
        return $this->texts([$key => $fallback], $this->language($language))[$key];
    }

    public static function usesHan(string $language): bool
    {
        return preg_match('/^(zh|ja|yue)(-|$)/i', $language) === 1;
    }

    public static function hasHan(?string $text): bool
    {
        $plain = html_entity_decode(strip_tags($text ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return preg_match('/\p{Han}/u', $plain) === 1;
    }

    public function interfaceText(string $key, string $language, string $fallback): string
    {
        $text = ContentLanguage::find($language)?->pack[$key] ?? null;

        return filled($text) && (self::usesHan($language) || ! self::hasHan($text)) ? $text : $fallback;
    }

    public function memberText(string $key, string $language, ?string $fallback = null): array
    {
        return $this->memberTexts([$key => $fallback], $language)[$key];
    }

    public function memberTexts(array $fallbacks, string $language): array
    {
        $result = $this->texts($fallbacks, $language);
        if (self::usesHan($language)) {
            return $result;
        }

        $unavailable = array_filter($result, fn (array $entry) => self::hasHan($entry['text']));
        $english = $language === 'en' ? [] : $this->texts(array_intersect_key($fallbacks, $unavailable), 'en');
        foreach ($unavailable as $key => $entry) {
            if ($key === 'home.tagline' && $entry['source_text'] === self::DEFAULT_TAGLINE) {
                $localized = $this->interfaceText('intro', $language, '');
                if (filled($localized)) {
                    $result[$key]['text'] = $localized;
                    $result[$key]['translation_status'] = 'fallback';
                    continue;
                }
            }
            $fallback = $english[$key] ?? [];
            $text = $fallback['text'] ?? null;
            $hasFallback = filled($text) && ! self::hasHan($text);
            $result[$key]['text'] = $hasFallback ? $text : null;
            if (array_key_exists('html', $entry)) {
                $result[$key]['html'] = $hasFallback ? $fallback['html'] : null;
            }
            $result[$key]['translation_status'] = $hasFallback ? 'fallback'
                : ($entry['translation_status'] === 'translated' ? 'missing' : $entry['translation_status']);
        }

        return $result;
    }

    public function texts(array $fallbacks, string $language): array
    {
        if ($fallbacks === []) {
            return [];
        }

        $sources = ContentSource::query()->whereKey(array_keys($fallbacks))->get()->keyBy('key');
        $translations = $language === self::DEFAULT_LANGUAGE
            ? collect()
            : DB::table('content_translations')->where('language_code', $language)
                ->whereIn('content_key', array_keys($fallbacks))->get()->keyBy('content_key');

        $result = [];
        foreach ($fallbacks as $key => $fallback) {
            $source = $sources->get($key);
            $sourceText = $source === null || $source->source_text === '' ? $fallback : $source->source_text;
            $version = $source?->version ?? 0;
            $translation = $translations->get($key);
            $status = match (true) {
                $sourceText === null => 'missing',
                $language === self::DEFAULT_LANGUAGE, in_array($key, self::SETTINGS, true) => 'source',
                $translation?->status === 'manual' => 'translated',
                $translation !== null && (int) $translation->source_version === $version => $translation->status,
                $source !== null => 'pending',
                default => 'missing',
            };
            $text = $status === 'translated' ? $translation->translation : $sourceText;
            $result[$key] = [
                'text' => $text,
                'source_text' => $sourceText,
                'version' => $version,
                'translation_status' => $status,
            ];
            if (in_array($key, self::RICH_SITE_KEYS, true)) {
                $body = $text === null ? ['text' => null, 'html' => null] : HelpArticle::displayBody($text);
                $result[$key]['html'] = $body['html'];
                $result[$key]['text'] = $body['text'];
                if ($sourceText !== null) {
                    $result[$key]['source_text'] = $text === $sourceText ? $body['text'] : HelpArticle::displayBody($sourceText)['text'];
                }
            }
        }

        return $result;
    }

    public function publish(string $key, ?string $text, bool $retryMissingTranslations = false): ContentSource
    {
        $text ??= '';
        if (! str_starts_with($key, FrontendCopy::PACK_PREFIX) || trim($text) === '') {
            $text = trim($text);
        }
        if ($key === 'home.tagline' && $text === '') {
            $text = self::DEFAULT_TAGLINE;
        }

        return DB::transaction(function () use ($key, $text, $retryMissingTranslations): ContentSource {
            DB::table('content_sources')->insertOrIgnore([
                'key' => $key,
                'source_text' => '',
                'version' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $source = ContentSource::query()->lockForUpdate()->findOrFail($key);
            $changed = $source->version === 0 || $source->source_text !== $text;
            if (! $changed && ! $retryMissingTranslations) {
                return $source;
            }

            if ($changed) {
                $source->update(['source_text' => $text, 'version' => $source->version + 1]);
            }
            if ($retryMissingTranslations) {
                DB::table('content_translations')->where('content_key', $source->key)
                    ->where('source_version', $source->version)->where('status', 'source')
                    ->where('language_code', '!=', self::DEFAULT_LANGUAGE)
                    ->update(['status' => 'pending', 'updated_at' => now()]);
            }
            foreach ($this->languages() as $language) {
                $this->queueTranslation($source, $language->code, refreshSeededPack: $changed);
            }

            return $source;
        }, 3);
    }

    public function queueTranslation(ContentSource $source, string $language, bool $refreshSeededPack = false, ?array $pack = null): bool
    {
        $linkedPack = $source->pack_source_locale !== null;
        $origin = $source->pack_source_locale ?? self::DEFAULT_LANGUAGE;
        if ($language === $origin || ($source->pack_source_text ?? $source->source_text) === '' || in_array($source->key, self::SETTINGS, true)) {
            return false;
        }

        $current = DB::table('content_translations')->where('content_key', $source->key)->where('language_code', $language)->first();
        if ($current && ((! $linkedPack && $current->status === 'manual') || (int) $current->source_version > $source->version ||
                ((int) $current->source_version === $source->version && in_array($current->status, ['translated', 'source'], true)))) {
            return false;
        }

        if (! $linkedPack && $current === null && str_starts_with($source->key, FrontendCopy::PACK_PREFIX)) {
            $key = substr($source->key, strlen(FrontendCopy::PACK_PREFIX));
            $pack ??= ContentLanguage::find($language)?->pack ?? [];
            if (isset($pack[$key]) && (! $refreshSeededPack || $pack[$key] !== FrontendCopy::seededTranslation($language, $key))) {
                return false;
            }
            if (isset($pack[$key])) {
                DB::table('content_translations')->insertOrIgnore([
                    'content_key' => $source->key, 'language_code' => $language, 'source_version' => $source->version,
                    'status' => 'pending', 'translation' => null, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }

        if (! app(ContentAi::class)->configured()) {
            return false;
        }

        $job = TranslateContent::dispatch($source->key, $language, $source->version)->afterCommit();
        if (str_starts_with($source->key, 'announcements.')) {
            $job->onQueue(TranslateContent::ANNOUNCEMENTS_QUEUE);
        }

        return true;
    }
}

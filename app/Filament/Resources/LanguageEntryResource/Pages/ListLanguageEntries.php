<?php

namespace App\Filament\Resources\LanguageEntryResource\Pages;

use App\Filament\Resources\LanguageEntryResource;
use App\Models\ContentLanguage;
use Filament\Resources\Pages\ListRecords;

class ListLanguageEntries extends ListRecords
{
    protected static string $resource = LanguageEntryResource::class;

    private array $packs = [];

    public function languageCode(): string
    {
        return $this->getTableFilterState('language')['value'] ?? 'en';
    }

    public function translation(string $key): ?string
    {
        return $this->pack()[substr($key, 5)] ?? null;
    }

    public function translationKeys(?string $search = null): array
    {
        $pack = $this->pack();
        if ($search !== null && $search !== '') {
            $pack = array_filter($pack, fn (string $text): bool => mb_stripos($text, $search) !== false);
        }

        return array_map(fn (string $key): string => 'pack.'.$key, array_keys($pack));
    }

    public function clearPack(): void
    {
        $this->packs = [];
    }

    private function pack(): array
    {
        $code = $this->languageCode();

        return $this->packs[$code] ??= ContentLanguage::find($code)?->pack ?? [];
    }
}

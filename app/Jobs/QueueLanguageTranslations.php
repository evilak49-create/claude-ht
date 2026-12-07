<?php

namespace App\Jobs;

use App\Models\ContentLanguage;
use App\Models\ContentSource;
use App\Services\ContentCatalog;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class QueueLanguageTranslations implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $language) {}

    public function handle(ContentCatalog $catalog): void
    {
        $language = ContentLanguage::find($this->language);
        if ($language === null) {
            return;
        }

        ContentSource::query()
            ->when(! $language->enabled || $language->code === ContentCatalog::DEFAULT_LANGUAGE,
                fn ($query) => $query->whereNotNull('pack_source_locale'))
            ->lazyById(100, 'key')->each(function (ContentSource $source) use ($catalog, $language): void {
            $catalog->queueTranslation($source, $this->language, pack: $language->pack);
        });
    }
}

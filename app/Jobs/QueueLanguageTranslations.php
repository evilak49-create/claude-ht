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
        if (! ContentLanguage::query()->where('enabled', true)->whereKey($this->language)->exists()) {
            return;
        }

        ContentSource::query()->lazyById(100, 'key')->each(fn (ContentSource $source) => $catalog->queueTranslation($source, $this->language));
    }
}

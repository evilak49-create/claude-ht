<?php

namespace App\Console\Commands;

use App\Models\ContentSource;
use App\Services\ContentAi;
use App\Services\ContentCatalog;
use Illuminate\Console\Command;

class QueueContentTranslations extends Command
{
    protected $signature = 'content:translate {--language=}';

    protected $description = 'Queue missing or failed translations for the latest Chinese content';

    public function handle(ContentCatalog $catalog, ContentAi $ai): int
    {
        if (! $ai->configured()) {
            $this->error('Configure CONTENT_AI_ENDPOINT and CONTENT_AI_MODEL first.');

            return self::FAILURE;
        }

        $requested = $this->option('language');
        $languages = $catalog->languages()->pluck('code')->when($requested, fn ($codes) => $codes->filter(fn ($code) => $code === $requested));
        if ($languages->isEmpty()) {
            $this->error('The selected language is unavailable.');

            return self::FAILURE;
        }

        $queued = 0;
        foreach (ContentSource::query()->cursor() as $source) {
            foreach ($languages as $language) {
                $queued += (int) $catalog->queueTranslation($source, $language);
            }
        }
        $this->info("Queued {$queued} translation jobs.");

        return self::SUCCESS;
    }
}

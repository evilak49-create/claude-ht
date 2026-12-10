<?php

use App\Models\ContentLanguage;
use App\Models\ContentSource;
use App\Models\HelpArticle;
use App\Services\ContentCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $languages = ContentLanguage::query()->get()->keyBy('code');
            $default = $languages->get(ContentCatalog::DEFAULT_LANGUAGE)->pack;
            $original = $this->copy($default);
            $article = HelpArticle::query()->firstOrCreate(['slug' => HelpArticle::ACCOUNT_COST_SLUG], [
                'type' => HelpArticle::COST_NOTICE,
                'title' => $original['title'],
                'body' => $original['body'],
                'published' => true,
            ]);

            if (! $article->wasRecentlyCreated) {
                return;
            }

            foreach ($original as $field => $value) {
                $source = ContentSource::query()->firstOrCreate(['key' => $article->contentKey($field)], [
                    'source_text' => $value,
                    'version' => 1,
                ]);

                foreach ($languages as $language) {
                    if ($language->code === ContentCatalog::DEFAULT_LANGUAGE) {
                        continue;
                    }

                    DB::table('content_translations')->insertOrIgnore([
                        'content_key' => $source->key,
                        'language_code' => $language->code,
                        'translation' => $this->copy($language->pack + $default)[$field],
                        'source_version' => $source->version,
                        'status' => 'translated',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        }, 3);
    }

    private function copy(array $pack): array
    {
        $fee = str_replace('{policy}', '<strong>'.e($pack['rental.accountCostFeePolicy']).'</strong>',
            e($pack['rental.accountCostFeeNotice']));
        $body = fn (string $subtitle, string $explanation): string =>
            '<p><strong>'.e($pack[$subtitle]).'</strong></p><p>'.e($pack[$explanation]).'</p><p>'.$fee.'</p>';

        return [
            'title' => $pack['rental.accountCostTitle'],
            'body' => $body('rental.accountCostReferenceSubtitle', 'rental.accountCostReferenceExplanation'),
            'shop_body' => $body('rental.accountCostShopSubtitle', 'rental.accountCostShopPaid'),
        ];
    }

    public function down(): void
    {
        // Preserve the published article and any administrator edits.
    }
};

<?php

use App\Models\HelpArticle;
use App\Services\ContentCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

return new class extends Migration
{
    public function up(): void
    {
        $revision = 'claude-app-tutorial-2026-12-12';
        $source = database_path('data/'.$revision);
        $copy = json_decode(file_get_contents($source.'/content.json'), true, flags: JSON_THROW_ON_ERROR);

        foreach (['app-store.png', 'subscriptions.png'] as $file) {
            $path = "images/articles/{$revision}/{$file}";
            $image = file_get_contents($source.'/'.$file);
            if ($image === false || ! Storage::disk('public')->put($path, $image)) {
                throw new RuntimeException("Could not publish the Claude tutorial image: {$file}");
            }
        }

        DB::transaction(function () use ($copy): void {
            $article = HelpArticle::query()->where('slug', 'claude-registration')->lockForUpdate()->firstOrFail();
            $body = array_map(HelpArticle::bodyForStorage(...), $copy['body']);

            $article->update(['title' => $copy['title'][0], 'body' => $body[0]]);
            $catalog = app(ContentCatalog::class);

            foreach (['title' => $copy['title'], 'body' => $body] as $field => [$chinese, $english]) {
                $key = $article->contentKey($field);
                DB::table('content_translations')->where('content_key', $key)->where('status', 'manual')
                    ->update(['status' => 'pending', 'updated_at' => now()]);
                $source = $catalog->publish($key, $chinese, retryMissingTranslations: true);
                DB::table('content_translations')->upsert([[
                    'content_key' => $key,
                    'language_code' => 'en',
                    'translation' => $english,
                    'source_version' => $source->version,
                    'status' => 'translated',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]], ['content_key', 'language_code'], ['translation', 'source_version', 'status', 'updated_at']);
            }
        }, 3);
    }

    public function down(): void
    {
        // Preserve later edits and the images referenced by the published article.
    }
};

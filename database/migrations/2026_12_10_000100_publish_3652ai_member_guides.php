<?php

use App\Models\HelpArticle;
use App\Services\ContentCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $guides = json_decode(file_get_contents(database_path('data/member-guides-3652ai.json')), true, flags: JSON_THROW_ON_ERROR);

        DB::transaction(function () use ($guides): void {
            foreach ($guides as $guide) {
                [$chinese, $english] = array_map(
                    fn (string $body): string => HelpArticle::bodyForStorage(Str::markdown($body, [
                        'html_input' => 'strip',
                        'allow_unsafe_links' => false,
                    ])),
                    $guide['body'],
                );

                $key = $guide['key'];
                if ($guide['type'] === null) {
                    $this->publish($key, $chinese, $english);

                    continue;
                }

                HelpArticle::query()->updateOrCreate(['slug' => $key], [
                    'type' => $guide['type'],
                    'sort_order' => $guide['sort_order'],
                    'published' => true,
                    'title' => $guide['title'][0],
                    'body' => $chinese,
                ]);
                $this->publish("help.{$key}.title", ...$guide['title']);
                $this->publish("help.{$key}.body", $chinese, $english);
            }
        }, 3);
    }

    private function publish(string $key, string $chinese, string $english): void
    {
        $previous = DB::table('content_sources')->where('key', $key)->value('source_text');
        if ($previous !== $chinese) {
            DB::table('content_translations')->where('content_key', $key)->where('status', 'manual')
                ->update(['status' => 'pending', 'updated_at' => now()]);
        }

        $source = app(ContentCatalog::class)->publish($key, $chinese);
        DB::table('content_translations')->updateOrInsert(
            ['content_key' => $key, 'language_code' => 'en'],
            ['translation' => $english, 'source_version' => $source->version, 'status' => 'translated', 'updated_at' => now(), 'created_at' => now()],
        );
    }

    public function down(): void
    {
        // Published content can be edited independently after this release.
    }
};

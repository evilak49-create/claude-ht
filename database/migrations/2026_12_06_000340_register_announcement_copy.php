<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        DB::table('announcements')->select('id', 'title', 'body')->chunkById(100, function ($announcements) use ($now): void {
            $sources = $announcements->flatMap(fn ($announcement) => array_map(fn (string $field) => [
                'key' => "announcements.{$announcement->id}.{$field}", 'source_text' => $announcement->{$field},
                'version' => 1, 'created_at' => $now, 'updated_at' => $now,
            ], ['title', 'body']));
            DB::table('content_sources')->insertOrIgnore($sources->all());
        });
    }

    public function down(): void
    {
        DB::table('content_sources')->where('key', 'like', 'announcements.%')->delete();
    }
};

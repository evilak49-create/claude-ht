<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $seed = json_decode(file_get_contents(database_path('data/frontend-copy.json')), true, flags: JSON_THROW_ON_ERROR);
        $timestamp = now();
        foreach (['zh-CN', 'en'] as $index => $code) {
            $language = DB::table('content_languages')->where('code', $code)->first();
            $pack = json_decode($language->pack, true, flags: JSON_THROW_ON_ERROR);
            $updated = $pack + array_map(fn (array $pair) => $pair[$index], $seed);
            if ($updated !== $pack) {
                DB::table('content_languages')->where('code', $code)->update([
                    'pack' => json_encode($updated, JSON_THROW_ON_ERROR),
                    'pack_version' => $language->pack_version + 1,
                    'updated_at' => $timestamp,
                ]);
            }
            if ($code === 'zh-CN') {
                foreach ($seed as $key => $pair) {
                    $this->add("pack.$key", $updated[$key], $timestamp);
                }
            }
        }

        foreach (DB::table('rental_projects')->cursor() as $project) {
            $this->add("rental_projects.{$project->id}.name", $project->name, $timestamp);
            foreach (json_decode($project->application_fields, true, flags: JSON_THROW_ON_ERROR) ?? [] as $field) {
                $this->add("rental_projects.{$project->id}.fields.{$field['key']}", $field['label'], $timestamp);
            }
        }
        foreach (DB::table('investment_projects')->cursor() as $project) {
            $this->add("investment_projects.{$project->id}.name", $project->name, $timestamp);
        }
        foreach (DB::table('help_articles')->cursor() as $article) {
            $this->add("help.{$article->slug}.title", $article->title, $timestamp);
            $this->add("help.{$article->slug}.body", $article->body, $timestamp);
        }

        // The previous frontend replaced this exact legacy value when rendering the live homepage.
        $tagline = DB::table('content_sources')->where('key', 'home.tagline')
            ->where('source_text', '出租您的账号，获得超高额收益')->first();
        if ($tagline) {
            DB::table('content_sources')->where('key', $tagline->key)->update([
                'source_text' => '出租你的账号，获得超高收益', 'version' => $tagline->version + 1, 'updated_at' => $timestamp,
            ]);
            DB::table('content_translations')->where('content_key', $tagline->key)->where('source_version', $tagline->version)
                ->update(['source_version' => $tagline->version + 1, 'updated_at' => $timestamp]);
        }
    }

    private function add(string $key, string $text, mixed $timestamp): void
    {
        DB::table('content_sources')->insertOrIgnore([
            'key' => $key, 'source_text' => $text, 'version' => 1,
            'created_at' => $timestamp, 'updated_at' => $timestamp,
        ]);
    }

    public function down(): void
    {
        // Retain administrator edits and language pack entries on rollback.
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_languages', function (Blueprint $table) {
            $table->string('code', 16)->primary();
            $table->string('label', 64);
            $table->boolean('enabled')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->json('pack');
            $table->unsignedBigInteger('pack_version')->default(1);
            $table->timestamps();
        });

        Schema::create('content_sources', function (Blueprint $table) {
            $table->string('key', 180)->primary();
            $table->text('source_text');
            $table->unsignedBigInteger('version');
            $table->timestamps();
        });

        Schema::create('content_translations', function (Blueprint $table) {
            $table->string('content_key', 180);
            $table->string('language_code', 16);
            $table->unsignedBigInteger('source_version');
            $table->string('status', 16);
            $table->text('translation')->nullable();
            $table->timestamps();
            $table->primary(['content_key', 'language_code']);
            $table->foreign('content_key')->references('key')->on('content_sources')->cascadeOnDelete();
            $table->foreign('language_code')->references('code')->on('content_languages')->cascadeOnDelete();
        });

        Schema::create('help_articles', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 100)->unique();
            $table->string('title');
            $table->text('body');
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('published')->default(true);
            $table->timestamps();
        });

        Schema::create('support_conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->timestamps();
        });

        Schema::create('support_exchanges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('support_conversation_id')->constrained()->cascadeOnDelete();
            $table->uuid('request_id');
            $table->text('question');
            $table->text('answer')->nullable();
            $table->string('language', 16);
            $table->string('state', 16)->default('processing');
            $table->timestamp('answered_at')->nullable();
            $table->timestamps();
            $table->unique(['support_conversation_id', 'request_id']);
        });

        $initial = json_decode(file_get_contents(database_path('data/content-defaults.json')), true, flags: JSON_THROW_ON_ERROR);
        $timestamps = ['created_at' => now(), 'updated_at' => now()];
        foreach ($initial['languages'] as $language) {
            $language['pack'] = json_encode($language['pack'], JSON_THROW_ON_ERROR);
            DB::table('content_languages')->insert($language + $timestamps);
        }

        $texts = $initial['texts'];
        foreach ($initial['articles'] as $article) {
            foreach (['title', 'body'] as $field) {
                $texts["help.{$article['slug']}.{$field}"] = $article[$field];
                $article[$field] = $article[$field][0];
            }
            DB::table('help_articles')->insert($article + $timestamps);
        }

        foreach ($texts as $key => [$source, $english]) {
            DB::table('content_sources')->insert(['key' => $key, 'source_text' => $source, 'version' => 1] + $timestamps);
            DB::table('content_translations')->insert([
                'content_key' => $key, 'language_code' => 'en', 'source_version' => 1,
                'status' => 'translated', 'translation' => $english,
            ] + $timestamps);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('support_exchanges');
        Schema::dropIfExists('support_conversations');
        Schema::dropIfExists('help_articles');
        Schema::dropIfExists('content_translations');
        Schema::dropIfExists('content_sources');
        Schema::dropIfExists('content_languages');
    }
};

<?php

namespace App\Filament\Resources\HelpArticleResource\Pages;

use App\Filament\Resources\HelpArticleResource;
use App\Models\ContentSource;
use App\Models\HelpArticle;
use App\Services\FrontendCopy;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditHelpArticle extends EditRecord
{
    protected static string $resource = HelpArticleResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $article = $this->getRecord();
        if (isset(HelpArticle::SITE_ARTICLES[$article->slug])) {
            $source = ContentSource::query()->findOrFail($article->contentKey('body'));
            $data['body'] = $source->source_text;
            $data['translations'] = app(FrontendCopy::class)->values($source);
        }

        if ($article->slug === HelpArticle::ACCOUNT_COST_SLUG) {
            $data['shop_body'] = ContentSource::query()->findOrFail($article->contentKey('shop_body'))->source_text;
        }

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return HelpArticleResource::save($data, $record);
    }
}

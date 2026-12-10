<?php

namespace App\Filament\Resources\SiteContentResource\Pages;

use App\Filament\Resources\SiteContentResource;
use App\Models\ContentSource;
use App\Models\HelpArticle;
use App\Services\ContentCatalog;
use App\Services\FrontendCopy;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EditSiteContent extends EditRecord
{
    protected static string $resource = SiteContentResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $record = $this->getRecord();

        return $data + [
            'translations' => in_array($record->key, ContentCatalog::SETTINGS, true)
                ? [] : app(FrontendCopy::class)->values($record),
        ];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return DB::transaction(function () use ($record, $data): ContentSource {
            $text = $data['source_text'] ?? null;
            if ($record->key === 'help.payout_slug') {
                ContentSource::query()->lockForUpdate()->findOrFail($record->key);
                if (! HelpArticle::query()->where('slug', $text)->where('published', true)->where('type', HelpArticle::HELP_CENTER)->exists()) {
                    throw ValidationException::withMessages(['data.source_text' => '请选择已发布的帮助文章。']);
                }
            }

            try {
                return app(FrontendCopy::class)->save($record, $text, $data['translations'] ?? []);
            } catch (ValidationException $exception) {
                $errors = [];
                foreach ($exception->errors() as $field => $messages) {
                    $errors['data.'.$field] = $messages;
                }

                throw ValidationException::withMessages($errors);
            }
        }, 3);
    }

    protected function getRedirectUrl(): string
    {
        return SiteContentResource::getUrl('index');
    }
}

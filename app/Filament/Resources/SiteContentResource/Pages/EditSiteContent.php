<?php

namespace App\Filament\Resources\SiteContentResource\Pages;

use App\Filament\Resources\SiteContentResource;
use App\Models\ContentSource;
use App\Models\HelpArticle;
use App\Services\ContentCatalog;
use App\Services\FrontendCopy;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EditSiteContent extends EditRecord
{
    protected static string $resource = SiteContentResource::class;

    public function getTitle(): string|Htmlable
    {
        return $this->getRecord()->getKey() === SiteContentResource::COST_DIALOG_KEY ? '账号成本提示框' : parent::getTitle();
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $record = $this->getRecord();
        if ($record->key === SiteContentResource::COST_DIALOG_KEY) {
            $copy = app(FrontendCopy::class);
            $sources = $this->costDialogSources();
            foreach (array_keys(SiteContentResource::COST_DIALOG_FIELDS) as $field) {
                $source = $sources[SiteContentResource::costDialogSourceKey($field)];
                $data['cost_dialog'][$field] = ['source_text' => $source->source_text, 'translations' => $copy->values($source)];
            }

            return $data;
        }

        return $data + [
            'translations' => in_array($record->key, ContentCatalog::SETTINGS, true)
                ? [] : app(FrontendCopy::class)->values($record),
        ];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return DB::transaction(function () use ($record, $data): ContentSource {
            if ($record->getKey() === SiteContentResource::COST_DIALOG_KEY) {
                $sources = $this->costDialogSources();
                foreach (array_keys(SiteContentResource::COST_DIALOG_FIELDS) as $field) {
                    $source = $sources[SiteContentResource::costDialogSourceKey($field)];
                    $this->saveCopy($source, $data['cost_dialog'][$field], 'data.cost_dialog.'.$field.'.');
                }

                return $record->refresh();
            }

            $text = $data['source_text'] ?? null;
            if ($record->key === 'help.payout_slug') {
                ContentSource::query()->lockForUpdate()->findOrFail($record->key);
                if (! HelpArticle::query()->where('slug', $text)->where('published', true)->where('type', HelpArticle::HELP_CENTER)->exists()) {
                    throw ValidationException::withMessages(['data.source_text' => '请选择已发布的帮助文章。']);
                }
            }

            return $this->saveCopy($record, $data, 'data.');
        }, 3);
    }

    private function costDialogSources(): Collection
    {
        $keys = array_map(SiteContentResource::costDialogSourceKey(...), array_keys(SiteContentResource::COST_DIALOG_FIELDS));

        return ContentSource::query()->whereKey($keys)->get()->keyBy('key');
    }

    private function saveCopy(ContentSource $record, array $data, string $errorPrefix): ContentSource
    {
        try {
            return app(FrontendCopy::class)->save($record, $data['source_text'] ?? null, $data['translations'] ?? []);
        } catch (ValidationException $exception) {
            $errors = [];
            foreach ($exception->errors() as $field => $messages) {
                $errors[$errorPrefix.$field] = $messages;
            }

            throw ValidationException::withMessages($errors);
        }
    }

    protected function getRedirectUrl(): string
    {
        return SiteContentResource::getUrl('index');
    }
}

<?php

namespace App\Filament\Resources\LanguageEntryResource\Pages;

use App\Filament\Forms\ProseEditor;
use App\Filament\Resources\LanguageEntryResource;
use App\Models\ContentLanguage;
use App\Services\ContentCatalog;
use App\Services\FrontendCopy;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class EditLanguageEntry extends EditRecord
{
    protected static string $resource = LanguageEntryResource::class;

    #[Locked]
    public string $language;

    public function mount(int|string $record): void
    {
        $code = request()->query('language', 'en');
        abort_unless(is_string($code) && ContentLanguage::query()->whereKey($code)->exists(), 404);
        $this->language = $code;

        parent::mount($record);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            ProseEditor::plain('source_text', 12000)->label('简体中文')->required()->columnSpanFull(),
            ProseEditor::plain('translation', 12000)->label('译文')->columnSpanFull()
                ->visible(fn (): bool => $this->language !== ContentCatalog::DEFAULT_LANGUAGE),
        ]);
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $translations = app(FrontendCopy::class)->values($this->getRecord());

        return $data + ['translation' => $translations[$this->language] ?? ''];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        abort_unless(ContentLanguage::query()->whereKey($this->language)->exists(), 404);
        $translation = $data['translation'] ?? '';
        if ($this->language !== ContentCatalog::DEFAULT_LANGUAGE && filled($translation)
            && ! FrontendCopy::preservesPlaceholders($data['source_text'], $translation)) {
            throw ValidationException::withMessages(['data.translation' => '译文必须保留简体中文中的占位符。']);
        }
        if (! FrontendCopy::preservesPlaceholders($record->source_text, $data['source_text'])) {
            throw ValidationException::withMessages(['data.source_text' => '请保留简体中文文案中的占位符。']);
        }

        return app(FrontendCopy::class)->save($record, $data['source_text'],
            $this->language === ContentCatalog::DEFAULT_LANGUAGE ? [] : [$this->language => $translation]);
    }

    protected function getRedirectUrl(): string
    {
        return LanguageEntryResource::getUrl('index', ['filters' => ['language' => ['value' => $this->language]]]);
    }
}

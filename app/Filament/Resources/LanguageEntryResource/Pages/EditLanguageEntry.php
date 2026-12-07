<?php

namespace App\Filament\Resources\LanguageEntryResource\Pages;

use App\Filament\Forms\ProseEditor;
use App\Filament\Resources\LanguageEntryResource;
use App\Models\ContentLanguage;
use App\Services\ContentAi;
use App\Services\FrontendCopy;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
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
            ProseEditor::plain('text', 12000)
                ->label(fn (): string => ContentLanguage::findOrFail($this->language)->label)
                ->helperText(fn (): string => app(ContentAi::class)->configured()
                    ? '保存改动后，系统会以这段文案重新翻译同一位置的所有其他语言。'
                    : '保存改动后，所选语言先更新。配置默认 AI 后，其他语言会自动同步。')
                ->required()->columnSpanFull(),
        ]);
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $translations = app(FrontendCopy::class)->values($this->getRecord());

        return $data + ['text' => $translations[$this->language] ?? ''];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return app(FrontendCopy::class)->saveLinkedPack($record, $this->language, $data['text']);
    }

    protected function getRedirectUrl(): string
    {
        return LanguageEntryResource::getUrl('index', ['filters' => ['language' => ['value' => $this->language]]]);
    }
}

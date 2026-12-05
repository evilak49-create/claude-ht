<?php

namespace App\Filament\Resources\MemberResource\Pages;

use App\Filament\Forms\ProseEditor;
use App\Filament\Resources\MemberResource;
use App\Filament\Resources\Pages\RecordOperationForm;
use App\Services\MemberAdministration;
use Filament\Facades\Filament;
use Livewire\Attributes\Locked;

class ChangeMemberStatus extends RecordOperationForm
{
    protected static string $resource = MemberResource::class;

    #[Locked]
    public bool $disable;

    public function mount(int|string $record): void
    {
        parent::mount($record);
        $this->disable = $this->record->disabled_at === null;
    }

    public function getTitle(): string
    {
        return $this->disable ? '禁用账号' : '恢复账号';
    }

    protected function canOperate(): bool
    {
        return Filament::auth()->user()?->allows('members.status') ?? false;
    }

    protected function fields(): array
    {
        return [ProseEditor::plain('reason', 500)->label('原因')->required()];
    }

    protected function perform(array $data): void
    {
        app(MemberAdministration::class)->changeStatus(Filament::auth()->user(), $this->record, $this->disable, $data['reason']);
    }

    protected function successTitle(): string
    {
        return $this->disable ? '账号已禁用' : '账号已恢复';
    }

    public function returnUrl(): string
    {
        return MemberResource::getUrl('view', ['record' => $this->record]);
    }
}

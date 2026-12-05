<?php

namespace App\Filament\Resources\Pages;

use App\Services\BusinessRule;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Schema;

abstract class RecordOperationForm extends Page
{
    use InteractsWithRecord;

    protected string $view = 'filament.pages.record-operation-form';

    public ?array $data = [];

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        abort_unless($this->canOperate(), 403);
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components($this->fields())->columns(1)->statePath('data');
    }

    public function save(): void
    {
        abort_unless($this->canOperate(), 403);

        try {
            $this->perform($this->form->getState());
        } catch (BusinessRule $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();

            return;
        }

        Notification::make()->success()->title($this->successTitle())->send();
        $this->redirect($this->returnUrl());
    }

    public function returnUrl(): string
    {
        return static::getResource()::getUrl();
    }

    abstract protected function canOperate(): bool;

    abstract protected function fields(): array;

    abstract protected function perform(array $data): void;

    abstract protected function successTitle(): string;
}

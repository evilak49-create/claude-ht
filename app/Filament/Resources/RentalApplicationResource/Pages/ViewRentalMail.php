<?php

namespace App\Filament\Resources\RentalApplicationResource\Pages;

use App\Filament\Resources\RentalApplicationResource;
use App\Models\RentalApplication;
use App\Services\RentalMailbox;
use App\Support\AdminAccess;
use Filament\Resources\Pages\Page;
use Illuminate\Pagination\Paginator;
use Livewire\Attributes\Locked;
use Throwable;

class ViewRentalMail extends Page
{
    protected static string $resource = RentalApplicationResource::class;

    protected static ?string $title = '邮件详情';

    protected string $view = 'filament.pages.rental-mail';

    #[Locked]
    public int $recordId;

    public function mount(int $record): void
    {
        abort_unless(AdminAccess::allows('rentals.manage'), 403);
        $this->recordId = $record;
    }

    protected function getViewData(): array
    {
        abort_unless(AdminAccess::allows('rentals.manage'), 403);
        $application = RentalApplication::query()->whereNotNull('mailbox_provider')->findOrFail($this->recordId);
        $page = Paginator::resolveCurrentPage();
        $messages = [];
        $failed = false;
        try {
            foreach (app(RentalMailbox::class)->messages($application) as $index => $message) {
                if ($index < ($page - 1) * 10) {
                    continue;
                }
                $messages[] = ['subject' => $message['subject'], 'html' => RentalMailbox::preview($message['html'])];
                if (count($messages) > 10) {
                    break;
                }
            }
        } catch (Throwable) {
            $failed = true;
        }

        return ['messages' => new Paginator($messages, 10, $page, ['path' => request()->url()]), 'failed' => $failed];
    }
}

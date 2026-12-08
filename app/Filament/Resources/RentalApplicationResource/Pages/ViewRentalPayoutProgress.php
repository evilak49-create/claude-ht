<?php

namespace App\Filament\Resources\RentalApplicationResource\Pages;

use App\Filament\Resources\RentalApplicationResource;
use App\Models\RentalApplication;
use App\Models\WalletEntry;
use App\Services\BusinessCalendar;
use App\Services\RentalWorkflow;
use App\Support\AdminAccess;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

class ViewRentalPayoutProgress extends ViewRecord
{
    protected static string $resource = RentalApplicationResource::class;

    protected static ?string $title = '佣金发放进度';

    protected string $view = 'filament.pages.rental-payout-progress';

    public function getSubheading(): ?string
    {
        return $this->getRecord()->order_no.' · '.$this->getRecord()->project_name;
    }

    protected function getHeaderActions(): array
    {
        $record = $this->getRecord();

        return [
            Action::make('pauseCommission')->label('暂停佣金')->icon('heroicon-o-pause')->color('warning')
                ->visible(fn (): bool => $record->status === 'active' && $record->commission_paused_at === null)
                ->authorize(fn (): bool => AdminAccess::allows('rentals.manage'))->requiresConfirmation()
                ->modalDescription('暂停期间，已经到结算时间的日期会跳过，佣金为 0。订单按原日期到期。')
                ->action(fn (RentalWorkflow $workflow) => $this->changePause($workflow, true)),
            Action::make('resumeCommission')->label('恢复佣金')->icon('heroicon-o-play')->color('success')
                ->visible(fn (): bool => $record->status === 'active' && $record->commission_paused_at !== null)
                ->authorize(fn (): bool => AdminAccess::allows('rentals.manage'))->requiresConfirmation()
                ->modalDescription('从下一次结算继续发放，已跳过的日期不会补发。')
                ->action(fn (RentalWorkflow $workflow) => $this->changePause($workflow, false)),
        ];
    }

    private function changePause(RentalWorkflow $workflow, bool $paused): void
    {
        abort_unless(AdminAccess::allows('rentals.manage'), 403);
        $changed = $workflow->setCommissionPaused($this->getRecord(), $paused);
        $this->getRecord()->refresh();

        $notice = $changed
            ? Notification::make()->success()->title($paused ? '已暂停佣金' : '已恢复佣金')
            : Notification::make()->warning()->title('当前订单已结束或尚未开始发放');
        $notice->send();
    }

    protected function getViewData(): array
    {
        /** @var RentalApplication $application */
        $application = $this->getRecord();
        $processed = $application->processedPayoutDays();
        $skipped = array_fill_keys($application->skipped_payout_days ?? [], true);
        $start = $application->expires_at?->subDays($application->days - 1)
            ?? ($application->approved_at ? BusinessCalendar::firstPayout($application->approved_at) : null);
        $prefix = $application->id.':';
        $credits = WalletEntry::query()->where('user_id', $application->user_id)->where('type', 'rental')
            ->where('reference', 'like', $prefix.'%')->get()->keyBy(fn (WalletEntry $entry) => substr($entry->reference, strlen($prefix)));

        $days = [];
        for ($number = 1; $number <= $application->days; $number++) {
            $credit = $credits->get($number);
            [$status, $label, $amount] = match (true) {
                isset($skipped[$number]) => ['paused', '暂停未发放', 0],
                $credit !== null || $number <= $processed => ['paid', '已发放', $credit?->amount_cents ?? $application->daily_cents],
                in_array($application->status, ['cancelled', 'rejected'], true) => ['ended', '已终止', null],
                $start === null => ['scheduled', '待排期', null],
                default => ['scheduled', '待发放', null],
            };
            $days[$number] = [
                'number' => $number, 'status' => $status, 'label' => $label,
                'scheduled' => $start?->addDays($number - 1)->timezone(BusinessCalendar::TIMEZONE)->format('Y-m-d H:i'),
                'credited' => $credit?->created_at?->timezone(BusinessCalendar::TIMEZONE)->format('Y-m-d H:i:s'),
                'amount' => $amount === null ? '—' : 'USD '.number_format($amount / 100, 2),
            ];
        }

        return ['application' => $application, 'days' => $days, 'initialDay' => $days[max(1, $processed)] ?? reset($days)];
    }
}

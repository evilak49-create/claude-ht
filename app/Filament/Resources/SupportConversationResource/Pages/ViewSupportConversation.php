<?php

namespace App\Filament\Resources\SupportConversationResource\Pages;

use App\Filament\Resources\MemberResource;
use App\Filament\Resources\SupportConversationResource;
use App\Models\SupportConversation;
use App\Models\SupportExchange;
use Filament\Resources\Pages\ViewRecord;

class ViewSupportConversation extends ViewRecord
{
    protected static string $resource = SupportConversationResource::class;

    protected string $view = 'filament.support-conversation';

    protected function authorizeAccess(): void
    {
        abort_unless(SupportConversationResource::canAccess(), 403);
        parent::authorizeAccess();
    }

    public function getExtraBodyAttributes(): array
    {
        return ['class' => 'ops-page ops-support-detail'];
    }

    public function getTitle(): string
    {
        return '客服会话';
    }

    protected function getViewData(): array
    {
        /** @var SupportConversation $conversation */
        $conversation = $this->getRecord();
        $events = $conversation->exchanges()->orderBy('id')->get()->flatMap(function (SupportExchange $exchange): array {
            $events = [[
                'name' => '访客', 'text' => $exchange->question, 'date' => $exchange->created_at, 'exchange' => null,
            ]];
            if ($exchange->answer !== null && $exchange->answered_at !== null) {
                $events[] = [
                    'name' => $exchange->handoff_reason ? '系统 · 转人工' : 'AI',
                    'text' => $exchange->answer, 'date' => $exchange->answered_at, 'exchange' => $exchange,
                ];
            }

            return $events;
        })->sortBy('date');
        $contacts = SupportConversationResource::getEloquentQuery()->reorder()
            ->orderByDesc('last_message_at')->orderByDesc('id')->simplePaginate(30, pageName: 'contacts');

        return [
            'conversation' => $conversation,
            'contacts' => $contacts,
            'events' => $events,
            'memberUrl' => $conversation->member && MemberResource::canAccess()
                ? MemberResource::getUrl('index', ['tableSearch' => $conversation->member->phone ?? $conversation->user_id])
                : null,
        ];
    }
}

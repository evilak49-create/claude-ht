<?php

namespace App\Http\Controllers;

use App\Models\SupportConversation;
use App\Models\SupportExchange;
use App\Services\ContentCatalog;
use App\Services\HelpAssistant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class MemberSupportController extends Controller
{
    public function __construct(private readonly ContentCatalog $catalog) {}

    public function guest(Request $request, HelpAssistant $assistant): JsonResponse
    {
        $session = $request->validate(['session_id' => ['sometimes', 'uuid']])['session_id'] ?? (string) Str::uuid();

        return $this->sendMessage($request, $assistant, strtolower($session));
    }

    public function conversation(Request $request): JsonResponse
    {
        return $this->history($request, SupportConversation::query()->where('user_id', $request->user()->id)->first());
    }

    public function guestConversation(Request $request): JsonResponse
    {
        $session = $request->validate(['session_id' => ['required', 'uuid']])['session_id'];

        return $this->history($request, SupportConversation::query()->where('guest_id', strtolower($session))->first());
    }

    private function history(Request $request, ?SupportConversation $conversation): JsonResponse
    {
        $params = $request->validate([
            'language' => ['sometimes', 'string', 'max:16'],
            'before_exchange_id' => ['sometimes', 'integer', 'min:1'],
        ]);
        $language = $this->catalog->language($params['language'] ?? null);
        $exchanges = $conversation?->exchanges()->when(
            $params['before_exchange_id'] ?? null,
            fn ($query, $id) => $query->where('id', '<', $id),
        )->latest('id')->limit(26)->get() ?? collect();
        $page = $exchanges->take(25);
        $profile = $this->catalog->memberTexts(['support.name' => null, 'support.greeting' => null, 'support.avatar_url' => null], $language);
        $avatar = $profile['support.avatar_url']['text'];

        return response()->json(['data' => [
            'id' => $conversation?->id,
            'language' => $language,
            'name' => $profile['support.name'],
            'greeting' => $profile['support.greeting'],
            'avatar_url' => $avatar ? url($avatar) : null,
            'messages' => $page->reverse()->flatMap(fn (SupportExchange $exchange) => $this->messages($exchange))->sortBy('created_at')->values(),
            'next_before_exchange_id' => $exchanges->count() > 25 ? $page->last()->id : null,
        ]])->header('Cache-Control', 'no-store');
    }

    public function send(Request $request, HelpAssistant $assistant): JsonResponse
    {
        return $this->sendMessage($request, $assistant);
    }

    private function sendMessage(Request $request, HelpAssistant $assistant, ?string $guestId = null): JsonResponse
    {
        $params = $request->validate([
            'message' => ['required', 'string', $guestId ? 'max:500' : 'max:2000'],
            'language' => ['sometimes', 'string', 'max:16'],
            'request_id' => ['sometimes', 'uuid'],
        ]);
        $language = $this->catalog->language($params['language'] ?? null);
        $conversation = SupportConversation::query()->firstOrCreate($guestId
            ? ['guest_id' => $guestId]
            : ['user_id' => $request->user()->id]);
        $requestId = strtolower($params['request_id'] ?? (string) Str::uuid());

        [$exchange, $created, $inProgress, $conflict] = DB::transaction(function () use ($conversation, $params, $language, $requestId) {
            SupportConversation::query()->lockForUpdate()->findOrFail($conversation->id);
            $exchange = $conversation->exchanges()->where('request_id', $requestId)->first();
            if (! $exchange) {
                $exchange = $conversation->exchanges()->create([
                    'request_id' => $requestId, 'question' => $params['message'], 'language' => $language, 'state' => 'processing',
                ]);

                return [$exchange, true, false, false];
            }

            if ($exchange->question !== $params['message'] || $exchange->language !== $language) {
                return [$exchange, false, false, true];
            }
            if ($exchange->answered_at || $exchange->state === 'answered') {
                return [$exchange, false, false, false];
            }
            if ($exchange->state === 'processing' && $exchange->updated_at->isAfter(now()->subSeconds(max(30, config('content-ai.timeout') + 10)))) {
                return [$exchange, false, true, false];
            }
            $exchange->state = 'processing';
            $exchange->touch();

            return [$exchange, false, false, false];
        }, 3);

        if ($conflict) {
            return response()->json(['message' => '客服请求编号已用于其他消息。'], 409);
        }

        $base = ['conversation_id' => $conversation->id, 'exchange_id' => $exchange->id, 'request_id' => $requestId];
        if ($inProgress) {
            return response()->json(['data' => $base + ['state' => 'processing', 'question' => $this->messages($exchange)[0], 'reply' => null]], 202);
        }
        if (! $exchange->answered_at && $exchange->state !== 'answered') {
            $this->reply($conversation, $exchange, $assistant);
        }
        $messages = $this->messages($exchange);
        $reply = $messages[1] ?? null;
        if ($guestId) {
            $base += [
                'session_id' => $guestId, 'handoff_url' => $exchange->handoff_url,
                'handoff_label' => $exchange->handoff_label,
            ];
        }

        return response()->json(['data' => $base + [
            'state' => $exchange->state, 'question' => $messages[0], 'reply' => $guestId ? ($reply['message'] ?? null) : $reply,
        ]], ! $guestId && $created ? 201 : 200)->header('Cache-Control', 'no-store');
    }

    private function reply(SupportConversation $conversation, SupportExchange $exchange, HelpAssistant $assistant): void
    {
        $settings = $this->catalog->texts([
            'support.ai_enabled' => '1', 'support.ai_rules' => '', 'support.handoff_url' => '',
        ], ContentCatalog::DEFAULT_LANGUAGE);
        $reason = match (true) {
            preg_match('/转人工|人工客服|找人工|真人客服|\b(?:human|live agent|speak to (?:an )?agent|real person)\b/iu', $exchange->question) === 1 => 'requested',
            $settings['support.ai_enabled']['text'] === '0' => 'disabled',
            ! $assistant->available() => 'unavailable',
            default => null,
        };
        $answer = null;
        if ($reason === null) {
            try {
                $answer = $assistant->answer($conversation, $exchange, $settings['support.ai_rules']['text']);
                $reason = $answer === null || (! ContentCatalog::usesHan($exchange->language) && ContentCatalog::hasHan($answer))
                    ? 'unsupported' : null;
            } catch (Throwable $error) {
                $reason = $error instanceof ConnectionException ? 'timeout' : 'provider_error';
                Log::warning('Support AI could not answer.', ['exchange_id' => $exchange->id, 'exception_type' => $error::class]);
            }
        }
        if ($reason === null) {
            $exchange->update(['answer' => $answer, 'state' => 'answered', 'answered_at' => now()]);

            return;
        }

        $handoff = $this->catalog->memberTexts([
            'support.handoff_message' => '这条问题需要人工客服协助。',
            'support.handoff_label' => '联系人工客服',
        ], $exchange->language);
        $url = $settings['support.handoff_url']['text'];
        $exchange->update([
            'answer' => $handoff['support.handoff_message']['text'] ?? $this->catalog->interfaceText(
                'support.handoffFallback', $exchange->language, 'This question needs help from a support agent.',
            ),
            'state' => in_array($reason, ['provider_error', 'timeout'], true) ? 'failed' : 'handoff',
            'answered_at' => now(),
            'handoff_reason' => $reason,
            'handoff_url' => filter_var($url, FILTER_VALIDATE_URL) && in_array(parse_url($url, PHP_URL_SCHEME), ['https', 'http'], true) ? $url : null,
            'handoff_label' => $handoff['support.handoff_label']['text'] ?? $this->catalog->interfaceText(
                'support.handoffActionFallback', $exchange->language, 'Contact a support agent',
            ),
        ]);
    }

    public function guestHandoff(Request $request, int $exchange): JsonResponse
    {
        $session = $request->validate(['session_id' => ['required', 'uuid']])['session_id'];
        $conversation = SupportConversation::query()->where('guest_id', strtolower($session))->firstOrFail();

        return $this->recordHandoff($conversation, $exchange);
    }

    public function memberHandoff(Request $request, int $exchange): JsonResponse
    {
        $conversation = SupportConversation::query()->where('user_id', $request->user()->id)->firstOrFail();

        return $this->recordHandoff($conversation, $exchange);
    }

    private function recordHandoff(SupportConversation $conversation, int $id): JsonResponse
    {
        $exchange = $conversation->exchanges()->whereNotNull('handoff_url')->findOrFail($id);
        $conversation->exchanges()->whereKey($id)->whereNull('handoff_clicked_at')->update([
            'handoff_clicked_at' => now(), 'updated_at' => $exchange->updated_at,
        ]);

        return response()->json(['data' => ['recorded' => true]])->header('Cache-Control', 'no-store');
    }

    private function messages(SupportExchange $exchange): array
    {
        $messages = [
            [
                'id' => $exchange->id.'-member', 'exchange_id' => $exchange->id, 'request_id' => $exchange->request_id,
                'role' => 'member', 'message' => $exchange->question, 'state' => $exchange->state,
                'language' => $exchange->language, 'created_at' => $exchange->created_at->toISOString(),
            ],
        ];
        if ($exchange->answer !== null && $exchange->answered_at !== null) {
            $messages[] = [
                'id' => $exchange->id.'-assistant', 'exchange_id' => $exchange->id, 'request_id' => $exchange->request_id,
                'role' => $exchange->handoff_reason ? 'system' : 'assistant', 'message' => $exchange->answer,
                'language' => $exchange->language, 'created_at' => $exchange->answered_at->toISOString(),
                'handoff_url' => $exchange->handoff_url, 'handoff_label' => $exchange->handoff_label,
            ];
        }

        return $messages;
    }
}

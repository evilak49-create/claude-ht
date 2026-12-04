<?php

namespace App\Http\Controllers;

use App\Models\SupportConversation;
use App\Models\SupportExchange;
use App\Services\ContentCatalog;
use App\Services\HelpAssistant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class MemberSupportController extends Controller
{
    public function __construct(private readonly ContentCatalog $catalog) {}

    public function guest(Request $request, HelpAssistant $assistant): JsonResponse
    {
        $params = $request->validate([
            'message' => ['required', 'string', 'max:500'],
            'language' => ['sometimes', 'string', 'max:16'],
        ]);
        $language = $this->catalog->language($params['language'] ?? null);
        try {
            $answer = $assistant->answerQuestion($language, $params['message']);
        } catch (Throwable $error) {
            Log::warning('Guest support AI could not answer.', ['exception_type' => $error::class]);

            return response()->json(['message' => '客服暂时无法回复，请重试。'], 503)->header('Cache-Control', 'no-store');
        }

        return response()->json(['data' => ['reply' => $answer]])->header('Cache-Control', 'no-store');
    }

    public function conversation(Request $request): JsonResponse
    {
        $params = $request->validate([
            'language' => ['sometimes', 'string', 'max:16'],
            'before_exchange_id' => ['sometimes', 'integer', 'min:1'],
        ]);
        $language = $this->catalog->language($params['language'] ?? null);
        $conversation = $this->forMember($request);
        $exchanges = $conversation->exchanges()->when(
            $params['before_exchange_id'] ?? null,
            fn ($query, $id) => $query->where('id', '<', $id),
        )->latest('id')->limit(26)->get();
        $page = $exchanges->take(25);
        $profile = $this->catalog->texts(['support.name' => null, 'support.greeting' => null, 'support.avatar_url' => null], $language);
        $avatar = $profile['support.avatar_url']['text'];

        return response()->json(['data' => [
            'id' => $conversation->id,
            'language' => $language,
            'name' => $profile['support.name'],
            'greeting' => $profile['support.greeting'],
            'avatar_url' => $avatar ? url($avatar) : null,
            'messages' => $page->reverse()->flatMap(fn (SupportExchange $exchange) => $this->messages($exchange))->values(),
            'next_before_exchange_id' => $exchanges->count() > 25 ? $page->last()->id : null,
        ]]);
    }

    public function send(Request $request, HelpAssistant $assistant): JsonResponse
    {
        $params = $request->validate([
            'message' => ['required', 'string', 'max:2000'],
            'language' => ['sometimes', 'string', 'max:16'],
            'request_id' => ['sometimes', 'uuid'],
        ]);
        $language = $this->catalog->language($params['language'] ?? null);
        $conversation = $this->forMember($request);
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
            if ($exchange->state === 'answered') {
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

        $base = ['conversation_id' => $conversation->id, 'request_id' => $requestId];
        if ($inProgress) {
            return response()->json(['data' => $base + ['state' => 'processing', 'question' => $this->messages($exchange)[0], 'reply' => null]], 202);
        }
        if ($exchange->state !== 'answered') {
            try {
                $reply = $assistant->answer($conversation, $exchange);
                $exchange->update(['answer' => $reply, 'state' => 'answered', 'answered_at' => now()]);
            } catch (Throwable $error) {
                $exchange->update(['state' => 'failed']);
                Log::warning('Support AI could not answer.', ['exchange_id' => $exchange->id, 'exception_type' => $error::class]);

                return response()->json([
                    'message' => '客服暂时无法回复，请重试。',
                    'data' => $base + ['state' => 'failed', 'question' => $this->messages($exchange)[0], 'reply' => null],
                ], 503);
            }
        }
        [$question, $reply] = $this->messages($exchange);

        return response()->json(['data' => $base + ['state' => 'answered', 'question' => $question, 'reply' => $reply]], $created ? 201 : 200);
    }

    private function forMember(Request $request): SupportConversation
    {
        return SupportConversation::query()->firstOrCreate(['user_id' => $request->user()->id]);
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
        if ($exchange->state === 'answered') {
            $messages[] = [
                'id' => $exchange->id.'-assistant', 'exchange_id' => $exchange->id, 'request_id' => $exchange->request_id,
                'role' => 'assistant', 'message' => $exchange->answer,
                'language' => $exchange->language, 'created_at' => $exchange->answered_at->toISOString(),
            ];
        }

        return $messages;
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\AgentContest;
use App\Services\AgentContests;
use App\Services\Promotions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MemberPromotionsController extends Controller
{
    public function __construct(
        private readonly Promotions $promotions,
        private readonly AgentContests $contests,
    ) {}

    public function contest(Request $request, ?AgentContest $contest = null): JsonResponse
    {
        return response()->json(['data' => $this->contests->show($request->user(), $contest)]);
    }

    public function claimContest(Request $request, AgentContest $contest): JsonResponse
    {
        return response()->json(['data' => $this->contests->claim($request->user(), $contest)]);
    }

    public function egg(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->promotions->egg($request->user())]);
    }

    public function smash(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->promotions->smash($request->user(), $this->requestId($request))]);
    }

    public function tasks(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json(['data' => [
            ...$this->promotions->tasks($user),
            'overview' => [
                'agent_contest' => $this->contests->summary(),
                'egg_chances' => $this->promotions->eggChances($user),
            ],
        ]]);
    }

    public function claimTask(Request $request, string $kind): JsonResponse
    {
        $input = $request->validate(['tier_id' => ['required', 'integer', 'min:1']]);

        return response()->json(['data' => $this->promotions->claimTask($request->user(), $kind, (int) $input['tier_id'])]);
    }

    public function team(Request $request): JsonResponse
    {
        $input = $request->validate(['level' => ['sometimes', 'integer', 'between:1,3'], 'page' => ['sometimes', 'integer', 'min:1']]);

        return response()->json(['data' => $this->promotions->team($request->user(), (int) ($input['level'] ?? 1))]);
    }

    public function claimCommission(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->promotions->claimCommission($request->user(), $this->requestId($request))]);
    }

    private function requestId(Request $request): string
    {
        return $request->validate(['request_id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/D']])['request_id'];
    }
}

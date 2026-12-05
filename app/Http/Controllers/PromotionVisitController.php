<?php

namespace App\Http\Controllers;

use App\Services\ChannelAttribution;
use App\Services\PromotionTracking;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PromotionVisitController extends Controller
{
    public function __invoke(Request $request, ChannelAttribution $channels): JsonResponse
    {
        $data = $request->validate([
            'channel' => ['required', 'integer', 'min:1'], 'visitor' => ['required', 'uuid'],
            'fbclid' => ['sometimes', 'nullable', 'string', 'max:300', 'regex:/^[a-zA-Z0-9_.~-]+$/D'],
            'ttclid' => ['sometimes', 'nullable', 'string', 'max:300', 'regex:/^[a-zA-Z0-9_.~-]+$/D'],
        ]);
        $tracking = $channels->visit((int) $data['channel'], $data['visitor'], array_filter([
            'ua' => substr((string) $request->userAgent(), 0, 512),
            'ip' => $request->ip(),
            'fbc' => filled($data['fbclid'] ?? null) ? 'fb.1.'.now()->getTimestampMs().'.'.$data['fbclid'] : null,
            'ttclid' => $data['ttclid'] ?? null,
        ]));
        return response()->json(['data' => ['recorded' => true, 'tracking' => $tracking]]);
    }

    public function index(Request $request, PromotionTracking $tracking): JsonResponse
    {
        return response()->json(['data' => $tracking->pendingBrowser($request->user()->id)])->header('Cache-Control', 'no-store');
    }

    public function acknowledge(Request $request, PromotionTracking $tracking): JsonResponse
    {
        $data = $request->validate(['event_ids' => ['required', 'array', 'max:30'], 'event_ids.*' => ['string', 'regex:/^[0-9a-f]{64}$/D']]);
        $tracking->acknowledgeBrowser($request->user()->id, $data['event_ids']);
        return response()->json(['data' => ['acknowledged' => true]])->header('Cache-Control', 'no-store');
    }
}

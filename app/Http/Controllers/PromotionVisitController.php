<?php

namespace App\Http\Controllers;

use App\Services\ChannelAttribution;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PromotionVisitController extends Controller
{
    public function __invoke(Request $request, ChannelAttribution $channels): JsonResponse
    {
        $data = $request->validate(['channel' => ['required', 'integer', 'min:1'], 'visitor' => ['required', 'uuid']]);
        $channels->visit((int) $data['channel'], $data['visitor']);
        return response()->json(['data' => ['recorded' => true]]);
    }
}

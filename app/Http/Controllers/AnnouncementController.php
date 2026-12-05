<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use App\Models\HelpArticle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AnnouncementController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $announcements = Announcement::query()->published()
            ->when($user, fn ($query) => $query->whereNotIn('id', DB::table('announcement_dismissals')
                ->where('user_id', $user->id)->select('announcement_id')))
            ->latest('published_at')->latest('id')->get(['id', 'title', 'body', 'published_at']);

        return response()->json(['data' => $announcements->map(fn (Announcement $announcement): array => [
            ...$announcement->toArray(),
            'body_html' => HelpArticle::bodyHtml($announcement->body),
        ])])->header('Cache-Control', 'no-store');
    }

    public function dismiss(Request $request, int $announcement): JsonResponse
    {
        Announcement::query()->published()->findOrFail($announcement);
        DB::table('announcement_dismissals')->insertOrIgnore([
            'user_id' => $request->user()->id,
            'announcement_id' => $announcement,
        ]);

        return response()->json(['data' => ['dismissed' => true]])->header('Cache-Control', 'no-store');
    }
}

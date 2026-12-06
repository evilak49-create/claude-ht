<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use App\Models\HelpArticle;
use App\Services\ContentCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AnnouncementController extends Controller
{
    public function index(Request $request, ContentCatalog $catalog): JsonResponse
    {
        $locale = $request->validate(['language' => ['sometimes', 'nullable', 'string', 'max:16']]);
        $language = $catalog->language($locale['language'] ?? null);
        $user = $request->user();
        $announcements = Announcement::query()->published()
            ->when($user, fn ($query) => $query->whereNotIn('id', DB::table('announcement_dismissals')
                ->where('user_id', $user->id)->select('announcement_id')))
            ->latest('published_at')->latest('id')->get(['id', 'title', 'body', 'published_at']);

        $texts = $catalog->texts($announcements->flatMap(fn (Announcement $announcement): array => [
            $announcement->contentKey('title') => $announcement->title,
            $announcement->contentKey('body') => $announcement->body,
        ])->all(), $language);

        return response()->json(['data' => $announcements->map(function (Announcement $announcement) use ($texts): array {
            $body = $texts[$announcement->contentKey('body')];
            $html = HelpArticle::bodyHtml($body['text']);

            return [...$announcement->toArray(), 'title' => $texts[$announcement->contentKey('title')]['text'],
                'body' => $body['translation_status'] === 'translated' ? $html : $body['text'], 'body_html' => $html];
        })])->header('Cache-Control', 'no-store');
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

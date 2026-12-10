<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use App\Models\HelpArticle;
use App\Services\ContentAi;
use App\Services\ContentCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AnnouncementController extends Controller
{
    public function index(Request $request, ContentCatalog $catalog, ContentAi $ai): JsonResponse
    {
        $locale = $request->validate(['language' => ['sometimes', 'nullable', 'string', 'max:16']]);
        $language = $catalog->language($locale['language'] ?? null);
        $user = $request->user();
        $announcements = Announcement::query()->published()
            ->when($user, fn ($query) => $query->whereNotIn('id', DB::table('announcement_dismissals')
                ->where('user_id', $user->id)->select('announcement_id')))
            ->latest('published_at')->latest('id')->get(['id', 'title', 'body', 'published_at']);

        $texts = $catalog->memberTexts($announcements->flatMap(fn (Announcement $announcement): array => [
            $announcement->contentKey('title') => $announcement->title,
            $announcement->contentKey('body') => $announcement->body,
        ])->all(), $language);

        $canTranslate = $language !== ContentCatalog::DEFAULT_LANGUAGE && $announcements->isNotEmpty() && $ai->configured();
        $defaultTitle = $catalog->interfaceText('announcements.title', $language, 'Announcement');

        return response()->json(['data' => $announcements->map(function (Announcement $announcement) use ($texts, $canTranslate, $defaultTitle): array {
            $title = $texts[$announcement->contentKey('title')];
            $body = $texts[$announcement->contentKey('body')];
            $html = filled($body['text']) ? HelpArticle::bodyHtml($body['text']) : '';

            return [...$announcement->toArray(), 'title' => $title['text'] ?? $defaultTitle,
                'body' => $body['translation_status'] === 'translated' ? $html : $body['text'], 'body_html' => $html,
                'translation_pending' => $canTranslate && ($title['translation_status'] !== 'translated' || $body['translation_status'] !== 'translated')];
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

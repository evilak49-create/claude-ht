<?php

namespace App\Http\Controllers;

use App\Models\ContentLanguage;
use App\Models\HelpArticle;
use App\Services\ContentCatalog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

class PublicContentController extends Controller
{
    public function __construct(private readonly ContentCatalog $catalog) {}

    public function languages(Request $request): JsonResponse
    {
        return $this->cacheLanguage($request, response()->json(['data' => [
            'default' => ContentCatalog::DEFAULT_LANGUAGE,
            'languages' => $this->catalog->languages()->map(fn (ContentLanguage $language) => [
                'code' => $language->code,
                'label' => $language->label,
                'pack_url' => route('content.language-pack', ['code' => $language->code]),
                'pack_version' => $language->pack_version,
            ]),
        ]]));
    }

    public function pack(Request $request, string $code): JsonResponse
    {
        $language = ContentLanguage::query()->where('enabled', true)->findOrFail($code);
        $messages = $language->pack ?? [];
        if (! ContentCatalog::usesHan($language->code)) {
            $english = $language->code === 'en' ? [] : (ContentLanguage::find('en')?->pack ?? []);
            $valid = fn ($text) => is_string($text) && filled($text) && ! ContentCatalog::hasHan($text);
            $messages = array_filter($messages, $valid) + array_filter($english, $valid);
        }

        return $this->cacheLanguage($request, response()->json(['data' => [
            'code' => $language->code,
            'version' => $language->pack_version,
            'messages' => (object) $messages,
        ]]));
    }

    private function cacheLanguage(Request $request, JsonResponse $response): JsonResponse
    {
        $response->headers->set('Cache-Control', 'public, no-cache');
        $response->setEtag(hash('sha256', $response->getContent()));
        $response->isNotModified($request);

        return $response;
    }

    public function content(Request $request): JsonResponse
    {
        $language = $this->language($request);
        $keys = array_fill_keys([...ContentCatalog::SITE_KEYS, 'support.avatar_url', 'help.payout_slug'], null);
        $keys['home.tagline'] = ContentCatalog::DEFAULT_TAGLINE;
        $content = ['language' => $language];
        foreach ($this->catalog->memberTexts($keys, $language) as $key => $text) {
            Arr::set($content, $key, $text);
        }

        return response()->json(['data' => $content]);
    }

    public function versions(Request $request): JsonResponse
    {
        $language = $this->language($request);
        $params = $request->validate(['keys' => ['sometimes', 'array', 'max:50'], 'keys.*' => ['string', 'max:180']]);
        $keys = collect([...ContentCatalog::SITE_KEYS, 'support.avatar_url', 'help.payout_slug'])->mapWithKeys(fn (string $key) => [$key => $key]);
        if (isset($params['keys'])) {
            $requestedHelpSlugs = collect($params['keys'])->filter(fn (string $key) => preg_match('/^help\.([a-z0-9-]+)\.(title|body)$/D', $key))
                ->map(fn (string $key) => explode('.', $key)[1]);
            $publicHelp = $this->published()->whereIn('slug', $requestedHelpSlugs)->get();
            $keys = $keys->merge($publicHelp->mapWithKeys(fn (HelpArticle $article) => [
                "help.{$article->slug}.title" => $article->contentKey('title'),
                "help.{$article->slug}.body" => $article->contentKey('body'),
            ]))->only($params['keys']);
        }

        $texts = $this->catalog->texts(array_fill_keys($keys->values()->all(), null), $language);
        $versions = $keys->map(fn (string $key) => Arr::only($texts[$key], ['version', 'translation_status']));

        return response()->json(['data' => ['language' => $language, 'versions' => (object) $versions]]);
    }

    public function articles(Request $request): JsonResponse
    {
        $language = $this->language($request);
        $articles = $this->published()->where('type', HelpArticle::HELP_CENTER)->orderBy('sort_order')->orderBy('id')->get();
        $texts = $this->catalog->memberTexts($articles->mapWithKeys(fn (HelpArticle $article) => [
            $article->contentKey('title') => $article->title,
            $article->contentKey('body') => $article->body,
        ])->all(), $language);

        return response()->json(['data' => $articles->map(function (HelpArticle $article) use ($texts): array {
            $body = HelpArticle::displayBody($texts[$article->contentKey('body')]['text'] ?? '')['text'];
            return $this->summarize($article, $texts[$article->contentKey('title')])
                + ['summary' => Str::limit(Str::squish($body), 90)];
        })]);
    }

    public function article(Request $request, string $slug): JsonResponse
    {
        $language = $this->language($request);
        $article = $this->published()->where('slug', $slug)->firstOrFail();

        return response()->json(['data' => $this->detail($article, $language)]);
    }

    public function payoutAddress(Request $request): JsonResponse
    {
        $language = $this->language($request);
        $slug = $this->catalog->text('help.payout_slug', ContentCatalog::DEFAULT_LANGUAGE)['text'];
        $article = $this->published()->where('type', HelpArticle::HELP_CENTER)->where('slug', $slug)->firstOrFail();

        return response()->json(['data' => $this->detail($article, $language)]);
    }

    private function language(Request $request): string
    {
        $params = $request->validate(['language' => ['sometimes', 'string', 'max:16']]);

        return $this->catalog->language($params['language'] ?? null);
    }

    private function published(): Builder
    {
        return HelpArticle::query()->where('published', true);
    }

    private function summarize(HelpArticle $article, array $title): array
    {
        return ['id' => $article->id, 'slug' => $article->slug, 'type' => $article->type, 'sort_order' => $article->sort_order, 'title' => $title];
    }

    private function detail(HelpArticle $article, string $language): array
    {
        $defaults = [
            $article->contentKey('title') => $article->title,
            $article->contentKey('body') => $article->body,
        ];
        $shopBodyKey = $article->contentKey('shop_body');
        if ($article->slug === HelpArticle::ACCOUNT_COST_SLUG) {
            $defaults[$shopBodyKey] = null;
        }

        $texts = $this->catalog->memberTexts($defaults, $language);
        $body = $texts[$article->contentKey('body')];
        $detail = $this->summarize($article, $texts[$article->contentKey('title')])
            + ['body' => $body, 'body_html' => $body['html'] ?? HelpArticle::bodyHtml($body['text'] ?? '')];

        if (isset($texts[$shopBodyKey]['text'])) {
            $detail['shop_body_html'] = HelpArticle::bodyHtml($texts[$shopBodyKey]['text']);
        }

        return $detail;
    }
}

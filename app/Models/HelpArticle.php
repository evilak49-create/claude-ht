<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

class HelpArticle extends Model
{
    public const HELP_CENTER = 'help_center';

    public const COST_NOTICE = 'cost_notice';

    public const ACCOUNT_COST_SLUG = 'account-cost';

    public const REGISTRATION_TUTORIAL = 'registration_tutorial';

    public const SITE_ARTICLES = [
        'about' => ['type' => 'about', 'body_key' => 'about.body'],
        'rental-terms' => ['type' => 'rental_terms', 'body_key' => 'rental.terms'],
    ];

    public const TYPES = [
        self::REGISTRATION_TUTORIAL => '注册教程',
        self::HELP_CENTER => '帮助中心',
        self::COST_NOTICE => '成本提示',
        'rental_terms' => '租赁条款',
        'home_tagline' => '首页顶部文案',
        'agent_contest_rules' => '代理争霸规则',
        'golden_egg_rules' => '砸金蛋规则',
        'team_info' => '团队说明',
        'about' => '关于我们',
        'other' => '其他',
    ];

    protected $attributes = ['type' => self::HELP_CENTER];

    protected $fillable = ['slug', 'type', 'sort_order', 'published', 'title', 'body'];

    protected function casts(): array
    {
        return ['published' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::creating(function (HelpArticle $article): void {
            $article->slug ??= 'article-'.strtolower((string) Str::ulid());
        });
    }

    public static function bodyHtml(string $body): string
    {
        if (! preg_match('/^\s*<[a-z][a-z0-9]*(?:\s|>)/i', $body)) {
            return '<p>'.nl2br(e($body)).'</p>';
        }

        $sanitizer = new HtmlSanitizer((new HtmlSanitizerConfig)->allowSafeElements()
            ->allowRelativeLinks()->allowRelativeMedias()
            ->withMaxInputLength(262144)
            ->allowAttribute('width', 'img')->allowAttribute('height', 'img'));

        return $sanitizer->sanitize($body);
    }

    public static function bodyForStorage(string $body): string
    {
        $html = self::bodyHtml($body);

        if (preg_match('~\A<p>((?:[^<]|<br\s*/?>)*)</p>\z~i', $html, $paragraph) === 1) {
            $text = preg_replace('~<br\s*/?>~i', "\n", $paragraph[1]);

            return trim(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        return $html;
    }

    public static function displayBody(string $body): array
    {
        $html = blank($body) ? '' : self::bodyHtml($body);
        if (strip_tags($body) === $body) {
            return ['text' => $body, 'html' => $html];
        }

        $paragraphs = preg_replace('~<br\s*/?>|</(?:p|div|li|blockquote|h[1-6])>~i', "\n", $html);
        $text = trim(html_entity_decode(strip_tags($paragraphs), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return ['text' => $text, 'html' => $html];
    }

    public function contentKey(string $attribute): string
    {
        return $attribute === 'body'
            ? (self::SITE_ARTICLES[$this->slug]['body_key'] ?? "help.{$this->slug}.body")
            : "help.{$this->slug}.{$attribute}";
    }
}

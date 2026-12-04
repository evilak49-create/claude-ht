<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HelpArticle extends Model
{
    public const HELP_CENTER = 'help_center';

    public const REGISTRATION_TUTORIAL = 'registration_tutorial';

    public const TYPES = [
        self::REGISTRATION_TUTORIAL => '注册教程',
        self::HELP_CENTER => '帮助中心',
        'rental_terms' => '租赁条款',
        'other' => '其他',
    ];

    protected $attributes = ['type' => self::HELP_CENTER];

    protected $fillable = ['slug', 'type', 'sort_order', 'published', 'title', 'body'];

    protected function casts(): array
    {
        return ['published' => 'boolean'];
    }

    public function contentKey(string $attribute): string
    {
        return "help.{$this->slug}.{$attribute}";
    }
}

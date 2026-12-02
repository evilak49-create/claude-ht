<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HelpArticle extends Model
{
    protected $fillable = ['slug', 'sort_order', 'published', 'title', 'body'];

    protected function casts(): array
    {
        return ['published' => 'boolean'];
    }

    public function contentKey(string $attribute): string
    {
        return "help.{$this->slug}.{$attribute}";
    }
}

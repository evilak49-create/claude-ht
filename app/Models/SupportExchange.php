<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SupportExchange extends Model
{
    protected $fillable = ['request_id', 'question', 'answer', 'language', 'state', 'answered_at'];

    protected function casts(): array
    {
        return ['answered_at' => 'datetime'];
    }
}

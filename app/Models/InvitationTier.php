<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InvitationTier extends Model
{
    protected $fillable = ['kind', 'position', 'target', 'reward_cents'];
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PromotionSetting extends Model
{
    protected $fillable = [
        'egg_target_cents', 'egg_first_bps', 'egg_first_max_bps', 'egg_later_min_bps', 'egg_later_max_bps',
        'level_one_bps', 'level_two_bps', 'level_three_bps',
    ];

    public static function current(): self
    {
        return self::query()->findOrFail(1);
    }

    public function commissionRates(): array
    {
        return [
            1 => (int) $this->level_one_bps,
            2 => (int) $this->level_two_bps,
            3 => (int) $this->level_three_bps,
        ];
    }
}

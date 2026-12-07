<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 月ごとの成績と見直しの合図 1 か月分（docs/06 §9） */
class PortfolioMonth extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['value' => 'float', 'pnl' => 'float', 'return_pct' => 'float', 'market_pct' => 'float', 'max_drawdown' => 'float', 'signals' => 'array',
            'cut_pct' => 'float', 'cut_count' => 'integer', 'kept_pct' => 'float', 'kept_count' => 'integer'];
    }
}

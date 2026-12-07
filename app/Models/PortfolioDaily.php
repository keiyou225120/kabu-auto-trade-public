<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 運用の日ごとの評価（終値で評価。docs/06 §3） */
class PortfolioDaily extends Model
{
    protected $table = 'portfolio_daily';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['value' => 'float', 'realized' => 'float', 'unrealized' => 'float', 'peak' => 'float', 'drawdown' => 'float', 'buy_stopped' => 'boolean', 'switched' => 'boolean'];
    }
}

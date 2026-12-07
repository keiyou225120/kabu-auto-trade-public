<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * バックテストの日ごとの損益
 */
class BacktestDaily extends Model
{
    protected $table = 'backtest_daily';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['holding_count' => 'integer'];
    }
}

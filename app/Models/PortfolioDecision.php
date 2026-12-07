<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 判断の日の中身 1 日分（並びの上位・物差しの値・外した銘柄。docs/06 §9。CSV の書き出しに使う） */
class PortfolioDecision extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['candidates' => 'array', 'kept_codes' => 'array', 'universe_count' => 'integer', 'cut_count' => 'integer'];
    }
}

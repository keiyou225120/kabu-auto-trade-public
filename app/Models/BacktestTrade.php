<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * バックテストの売買イベント
 */
class BacktestTrade extends Model
{
    public const SIDE_LABELS = [
        'buy' => '買い',
        'sell' => '売り',
        'delist' => '上場廃止決済',
        'sell_skipped' => '売り見送り',
        'buy_skipped' => '買い見送り',
    ];

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'reason' => 'array',
        ];
    }

    public function stock(): BelongsTo
    {
        return $this->belongsTo(Stock::class, 'code', 'code');
    }

    public function sideLabel(): string
    {
        return self::SIDE_LABELS[$this->side] ?? $this->side;
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 帳簿の持ち株 1 件（買いから売りまで。docs/06 §3） */
class PortfolioPosition extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_CLOSED = 'closed';

    public const REASON_LABELS = ['trailing' => 'TR10', 'switch' => '切り替え', 'manual' => '手動', 'delist' => '上場廃止',
        // 売買ルールの売り条件（2026-11-24）。retry は売れなかった売りの出し直し
        'rule_A' => '売り A（順位）', 'rule_B' => '売り B（MA の下げ）', 'rule_C' => '売り C（下に抜けた）', 'rule_D' => '売り D（トレーリング）',
        'rule_E' => '売り E（保有日数）', 'rule_F' => '売り F（利確・損切り）', 'retry' => '出し直し'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['shares' => 'integer', 'buy_price' => 'float', 'peak' => 'float', 'last_price' => 'float', 'sell_price' => 'float', 'pnl' => 'float'];
    }
}

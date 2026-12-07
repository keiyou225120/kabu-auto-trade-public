<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 出す予定の注文 1 つ（夕方の判定で作り、送信・約定の結果を書き足す。docs/06 §3） */
class PlannedOrder extends Model
{
    public const STATUS_PLANNED = 'planned';

    public const STATUS_SENT = 'sent';

    public const STATUS_FILLED = 'filled';

    public const STATUS_PARTIAL = 'partial';

    /** 約定しなかった（寄らず・始値がない）。買いは見送り、売りは持ち続けて次の判定で判断し直す */
    public const STATUS_NOT_FILLED = 'not_filled';

    /** 送らなかった（8:50 に間に合わない など） */
    public const STATUS_SKIPPED = 'skipped';

    public const STATUS_ERROR = 'error';

    public const STATUS_LABELS = [
        self::STATUS_PLANNED => '予定', self::STATUS_SENT => '送信済み', self::STATUS_FILLED => '約定', self::STATUS_PARTIAL => '一部約定',
        self::STATUS_NOT_FILLED => '約定せず', self::STATUS_SKIPPED => '見送り', self::STATUS_ERROR => 'エラー',
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['shares' => 'integer', 'rank' => 'integer', 'filled_shares' => 'integer', 'filled_price' => 'float', 'sent_at' => 'datetime', 'reason_detail' => 'array'];
    }
}

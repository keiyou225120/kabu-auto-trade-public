<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 事前計算（daily_metrics の作り直し）の実行記録 */
class MetricsRun extends Model
{
    public const STATUS_RUNNING = 'running';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    /** すべて作り直す（画面のボタン・metrics:build） */
    public const MODE_FULL = 'full';

    /** 前回のあとに日足が入った・直された銘柄の、必要な行だけ計算し直す（取得のあと・毎晩の自動処理） */
    public const MODE_CHANGED = 'changed';

    /** 進み具合がこの分数より古い実行中の記録は、止まったとみなす */
    public const STALE_MINUTES = 15;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'finished_at' => 'datetime', 'heartbeat_at' => 'datetime'];
    }

    public function isRunning(): bool
    {
        return $this->status === self::STATUS_RUNNING;
    }
}

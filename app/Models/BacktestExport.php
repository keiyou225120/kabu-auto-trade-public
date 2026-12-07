<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * バックテスト結果の CSV 出力 1 回分
 */
class BacktestExport extends Model
{
    public const STATUS_QUEUED = 'queued';

    public const STATUS_RUNNING = 'running';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_LABELS = [
        self::STATUS_QUEUED => '待機中',
        self::STATUS_RUNNING => '作成中',
        self::STATUS_COMPLETED => '完了',
        self::STATUS_FAILED => '失敗',
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'mismatch' => 'boolean',
            'finished_at' => 'datetime',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(BacktestRun::class, 'backtest_run_id');
    }

    public function isActive(): bool
    {
        return in_array($this->status, [self::STATUS_QUEUED, self::STATUS_RUNNING], true);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * バックテストの実行 1 回分（docs/03 §2.3、§6）
 */
class BacktestRun extends Model
{
    public const STATUS_QUEUED = 'queued';

    public const STATUS_RUNNING = 'running';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    /** 実行待ち・実行中（同時に 1 件までに制限する対象） */
    public const ACTIVE_STATUSES = [self::STATUS_QUEUED, self::STATUS_RUNNING];

    public const STATUS_LABELS = [
        self::STATUS_QUEUED => '待機中',
        self::STATUS_RUNNING => '実行中',
        self::STATUS_COMPLETED => '完了',
        self::STATUS_FAILED => '失敗',
        self::STATUS_CANCELLED => '中止',
    ];

    protected $guarded = [];

    // date 型カラムは 'Y-m-d' の文字列のまま扱う
    protected function casts(): array
    {
        return [
            'condition_snapshot' => 'array',
            'target' => 'array',
            'cancel_requested' => 'boolean',
            'is_favorite' => 'boolean',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'heartbeat_at' => 'datetime',
        ];
    }

    public function condition(): BelongsTo
    {
        return $this->belongsTo(SimulationCondition::class, 'simulation_condition_id');
    }

    public function trades(): HasMany
    {
        return $this->hasMany(BacktestTrade::class);
    }

    public function exports(): HasMany
    {
        return $this->hasMany(BacktestExport::class);
    }

    public function daily(): HasMany
    {
        return $this->hasMany(BacktestDaily::class);
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE_STATUSES, true);
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }

    /**
     * 月あたり利回り（%）＝ 利回り ÷ 期間の営業日数 × 20（2026-11-11。期間の長さが違う結果どうしを比べるため）。
     * 利回りがない・営業日数がない結果は null
     */
    public function monthlyReturn(): ?string
    {
        return $this->return_rate === null || ! $this->total_days
            ? null
            : \App\Services\Backtest\BacktestResultPresenter::perMonth(\App\Domain\MarketData\Decimal::normalize($this->return_rate, 6), (int) $this->total_days);
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    /** 元の条件が削除されたか */
    public function isConditionDeleted(): bool
    {
        return $this->simulation_condition_id === null;
    }

    /** スナップショットから、保存しない条件モデルを作る（条件の表示部品を使い回すため） */
    public function snapshotCondition(): SimulationCondition
    {
        $attributes = $this->condition_snapshot;
        unset($attributes['id'], $attributes['updated_at']);

        return new SimulationCondition($attributes);
    }

    public function touchHeartbeat(array $attributes = []): void
    {
        $this->forceFill($attributes + ['heartbeat_at' => now()])->save();
    }

    public function finish(string $status, ?string $errorMessage = null, array $attributes = []): void
    {
        $this->forceFill($attributes + [
            'status' => $status,
            'error_message' => $errorMessage,
            'finished_at' => now(),
            'heartbeat_at' => now(),
        ])->save();
    }
}

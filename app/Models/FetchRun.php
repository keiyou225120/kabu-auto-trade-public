<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * データ取得の実行1回分の記録
 */
class FetchRun extends Model
{
    public const STATUS_RUNNING = 'running';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_PARTIAL_FAILED = 'partial_failed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    protected $guarded = [];

    // date 型カラムは 'Y-m-d' の文字列のまま扱う（時刻付きで保存されるのを避けるためキャストしない）
    protected function casts(): array
    {
        return [
            'cancel_requested' => 'boolean',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'heartbeat_at' => 'datetime',
        ];
    }

    public function fetchDates(): HasMany
    {
        return $this->hasMany(FetchDate::class);
    }

    public function isRunning(): bool
    {
        return $this->status === self::STATUS_RUNNING;
    }

    /** ジョブが生きている合図を更新する */
    public function touchHeartbeat(): void
    {
        $this->forceFill(['heartbeat_at' => now()])->save();
    }

    /** 実行を終了状態にする */
    public function finish(string $status, ?string $errorMessage = null): void
    {
        $this->forceFill([
            'status' => $status,
            'error_message' => $errorMessage,
            'processing_date' => null,
            'retry_message' => null,
            'finished_at' => now(),
            'heartbeat_at' => now(),
        ])->save();
    }
}

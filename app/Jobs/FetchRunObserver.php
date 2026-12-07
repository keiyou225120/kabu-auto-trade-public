<?php

namespace App\Jobs;

use App\Models\FetchRun;
use App\Services\JQuants\Exceptions\FetchCancelledException;
use App\Services\JQuants\WaitObserver;

/**
 * 通信の待ち時間中にクライアントから呼ばれ、
 * ハートビート更新・中止要求の確認・再試行中の表示を fetch_runs に書く。
 */
final class FetchRunObserver implements WaitObserver
{
    public function __construct(private readonly FetchRun $run) {}

    public function onWait(): void
    {
        $this->run->touchHeartbeat();

        // 中止は別のプロセス（画面・コマンド）が DB に書くので、毎回読み直す
        if (FetchRun::whereKey($this->run->id)->value('cancel_requested')) {
            throw new FetchCancelledException('中止要求を受け付けました');
        }
    }

    public function onRetry(string $message): void
    {
        $this->run->forceFill(['retry_message' => $message, 'heartbeat_at' => now()])->save();
    }

    public function onRecovered(): void
    {
        $this->run->forceFill(['retry_message' => null])->save();
    }
}

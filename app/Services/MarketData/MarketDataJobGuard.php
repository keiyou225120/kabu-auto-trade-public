<?php

namespace App\Services\MarketData;

use App\Models\BacktestRun;
use App\Models\FetchRun;
use App\Models\MetricsRun;
use Illuminate\Support\Facades\Cache;

/**
 * データ取得とバックテストを同時に実行しないための排他（docs/00 §5、01 §4）。
 *
 * 二重に担保する：
 *  1. 開始処理の一瞬だけ Cache::lock を取り、同時に2つの開始処理が走るのを防ぐ
 *  2. その中で DB の「実行中」レコードを確認する（何時間も続く実行中の状態は DB で表す）
 *
 * ロックを長時間持たないのは、PC が落ちたときにロックだけが残って二度と開始できなくなるのを避けるため。
 * バックテスト（BacktestCoordinator）も同じロックを使う。
 */
final class MarketDataJobGuard
{
    public const LOCK_NAME = 'market-data-job';

    /**
     * ロックを取った状態で $callback を実行する
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function exclusively(callable $callback): mixed
    {
        $lock = Cache::lock(self::LOCK_NAME, 30);

        if (! $lock->get()) {
            throw new FetchStartException('他の処理を開始しています。少し待ってからもう一度お試しください');
        }

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }

    /** 実行中の理由。何も実行中でなければ null */
    public function busyReason(): ?string
    {
        if (FetchRun::where('status', FetchRun::STATUS_RUNNING)->exists()) {
            return 'データ取得を実行中です';
        }

        if (BacktestRun::whereIn('status', BacktestRun::ACTIVE_STATUSES)->exists()) {
            return 'バックテストを実行中です。終わってから取得してください';
        }

        // 事前計算は株価を読みながら作り直すので、その間は取得しない（docs/03 §14）
        if (MetricsRun::where('status', MetricsRun::STATUS_RUNNING)->exists()) {
            return '事前計算を実行中です。終わってから取得してください';
        }

        return null;
    }
}

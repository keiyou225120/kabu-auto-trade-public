<?php

namespace App\Services\MarketData;

use App\Jobs\BuildDailyMetricsJob;
use App\Models\FetchRun;
use App\Models\MetricsRun;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

/**
 * 事前計算の開始（docs/03 §14）。データ取得と同時に動かないよう、実行状態とロックの両方で守る（CLAUDE.md 開発ルール 4）。
 * バックテストはこの表を使わないので、バックテスト中でも計算できる
 */
class MetricsCoordinator
{
    public function __construct(private readonly MarketDataJobGuard $guard) {}

    /**
     * @param  bool  $sync  true ならキューに入れず、この場で最後まで計算する（artisan コマンド用）
     *
     * @throws FetchStartException 開始できない理由
     */
    public function start(bool $sync = false, string $mode = MetricsRun::MODE_FULL): MetricsRun
    {
        $this->recoverStaleRuns();

        $run = $this->guard->exclusively(function () use ($mode) {
            if (FetchRun::where('status', FetchRun::STATUS_RUNNING)->exists()) {
                throw new FetchStartException('データ取得中です。取得が終わると自動で計算します');
            }
            if (MetricsRun::where('status', MetricsRun::STATUS_RUNNING)->exists()) {
                throw new FetchStartException('事前計算を実行中です');
            }

            return MetricsRun::create(['status' => MetricsRun::STATUS_RUNNING, 'mode' => $mode, 'started_at' => now(), 'heartbeat_at' => now()]);
        });

        if ($sync) {
            Bus::dispatchNow(new BuildDailyMetricsJob($run->id));

            return $run->fresh();
        }
        BuildDailyMetricsJob::dispatch($run->id);

        return $run;
    }

    /**
     * 必要な行だけ計算し直す（取得のあと・毎晩の自動処理。2026-11-18）。前回のあとに日足が入った・直された銘柄がなければ始めない（null）。
     * まだ一度も計算していなければ、すべて作り直す
     *
     * @throws FetchStartException
     */
    public function startChanged(bool $sync = false): ?MetricsRun
    {
        $since = MetricsRun::where('status', MetricsRun::STATUS_COMPLETED)->latest('id')->value('started_at');
        if ($since !== null && ! DB::table('daily_quotes')->where('updated_at', '>=', $since)->exists()) {
            return null;
        }

        return $this->start($sync, $since === null ? MetricsRun::MODE_FULL : MetricsRun::MODE_CHANGED);
    }

    /** 止まったままの実行中の記録を失敗にする（ワーカーが落ちたときなど） */
    public function recoverStaleRuns(): void
    {
        // 該当がなければ書き込まない（計算中の書き込みと重ならないように、まず読むだけで確かめる）
        $stale = MetricsRun::where('status', MetricsRun::STATUS_RUNNING)->where('heartbeat_at', '<', now()->subMinutes(MetricsRun::STALE_MINUTES));
        if (! $stale->clone()->exists()) {
            return;
        }
        $stale->update(['status' => MetricsRun::STATUS_FAILED, 'error_message' => '中断されました', 'finished_at' => now()]);
    }
}

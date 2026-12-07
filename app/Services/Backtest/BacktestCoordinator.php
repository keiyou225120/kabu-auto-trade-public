<?php

namespace App\Services\Backtest;

use App\Domain\Backtest\BacktestCondition;
use App\Jobs\RunBacktestJob;
use App\Models\BacktestRun;
use App\Models\FetchRun;
use App\Models\SimulationCondition;
use App\Services\MarketData\FetchStartException;
use App\Services\MarketData\MarketDataJobGuard;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;

/**
 * バックテストの開始・中止・自動復旧の窓口（docs/03 §2.2〜2.4）
 */
final class BacktestCoordinator
{
    /** 自動復旧で失敗扱いにしたときのエラー概要 */
    public const INTERRUPTED_MESSAGE = '中断されました';

    public function __construct(
        private readonly MarketDataJobGuard $guard,
        private readonly BacktestPreflight $preflight,
    ) {}

    /**
     * 実行前チェックをしてから、待機中の実行記録を作ってジョブを投入する
     *
     * @param  bool  $sync  true ならキューに入れず、この場でジョブを最後まで実行する（artisan コマンド用。ワーカー不要）
     * @param  array<string, mixed>|null  $target  対象（BacktestTarget::markets() か set()）。null なら 3 市場
     *
     * @throws BacktestStartException 開始できない理由
     */
    public function start(SimulationCondition $condition, string $startDate, string $endDate, bool $sync = false, ?array $target = null): BacktestRun
    {
        $this->recoverStaleRuns();
        $target ??= BacktestTarget::markets(SimulationCondition::DEFAULT_MARKETS);

        $snapshot = $condition->toSnapshot();
        $tradingDays = $this->preflight->tradingDays(BacktestCondition::fromSnapshot($snapshot), $startDate, $endDate);

        try {
            $run = $this->guard->exclusively(function () use ($condition, $snapshot, $startDate, $endDate, $tradingDays, $target) {
                if (FetchRun::where('status', FetchRun::STATUS_RUNNING)->exists()) {
                    throw new BacktestStartException('データ取得中のため実行できません。取得完了後に実行してください');
                }
                if (BacktestRun::whereIn('status', BacktestRun::ACTIVE_STATUSES)->exists()) {
                    throw new BacktestStartException('実行中のバックテストがあります。終わってから実行してください');
                }

                return BacktestRun::create([
                    'simulation_condition_id' => $condition->id,
                    'condition_name' => $condition->name,
                    'condition_snapshot' => $snapshot,
                    'target' => $target,
                    'target_label' => BacktestTarget::label($target),
                    // 休場日を指定された場合に備え、実際に使う営業日にそろえて保存する
                    'start_date' => max($startDate, $tradingDays[0]),
                    'end_date' => end($tradingDays),
                    'status' => BacktestRun::STATUS_QUEUED,
                    'heartbeat_at' => now(),
                ]);
            });
        } catch (FetchStartException $e) {
            // ロックを取れなかった（ほかの開始処理と重なった）
            throw new BacktestStartException($e->getMessage());
        }

        if ($sync) {
            // キュー（sync 接続を含む）を通さず、このプロセスで handle() を直接動かす
            Bus::dispatchNow(new RunBacktestJob($run->id));

            return $run->fresh();
        }

        RunBacktestJob::dispatch($run->id);

        return $run;
    }

    /** 中止を要求する。ジョブは判断日の区切りで気づいて止まる */
    public function cancel(BacktestRun $run): bool
    {
        if (! $run->isActive()) {
            return false;
        }

        if ($run->status === BacktestRun::STATUS_QUEUED) {
            // まだ始まっていなければ、その場で中止にする（ジョブは始まったときに状態を見て何もしない）
            $run->finish(BacktestRun::STATUS_CANCELLED);

            return true;
        }

        $run->forceFill(['cancel_requested' => true])->save();

        return true;
    }

    /**
     * 一定時間進捗が更新されない実行中の記録を「中断されました」にする（docs/03 §2.4）
     *
     * @return int 中断扱いにした件数
     */
    public function recoverStaleRuns(): int
    {
        $threshold = now()->subMinutes($this->staleMinutes());

        $stale = BacktestRun::where('status', BacktestRun::STATUS_RUNNING)
            ->where(fn ($q) => $q->where('heartbeat_at', '<', $threshold)->orWhereNull('heartbeat_at'))
            ->get();

        foreach ($stale as $run) {
            $run->finish(BacktestRun::STATUS_FAILED, self::INTERRUPTED_MESSAGE);
            Log::warning('バックテストを中断扱いにしました', ['backtest_run_id' => $run->id]);
        }

        return $stale->count();
    }

    /** 待機中のまま一定時間始まらない（キューワーカーが起動していない可能性がある）か */
    public function isWaitingTooLong(BacktestRun $run): bool
    {
        return $run->status === BacktestRun::STATUS_QUEUED
            && $run->created_at->lt(now()->subMinutes($this->staleMinutes()));
    }

    private function staleMinutes(): int
    {
        // データ取得と同じ 15 分（暫定）を使う
        return (int) config('services.jquants.stale_minutes');
    }
}

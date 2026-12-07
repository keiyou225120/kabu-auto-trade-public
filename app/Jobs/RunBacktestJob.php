<?php

namespace App\Jobs;

use App\Domain\Backtest\BacktestCancelledException;
use App\Domain\Backtest\BacktestCondition;
use App\Domain\Backtest\BacktestEngine;
use App\Domain\Backtest\BacktestResult;
use App\Domain\Backtest\Num;
use App\Models\BacktestRun;
use App\Services\Backtest\BacktestPreflight;
use App\Services\Backtest\BacktestResultPresenter;
use App\Services\Backtest\BacktestTarget;
use App\Services\Backtest\BacktestStartException;
use App\Services\Backtest\DatabasePriceSource;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * バックテストを 1 回実行し、結果を保存する（docs/03 §2.3）。
 * 計算は BacktestEngine（DB を知らない）に任せ、このジョブは「DB から読む・進捗を書く・結果を保存する」だけを行う。
 */
class RunBacktestJob implements ShouldQueue
{
    use Queueable;

    /** キューの再配布（DB_QUEUE_RETRY_AFTER＝1000 秒）より短くし、同じ実行が二重に走らないようにする */
    public int $timeout = 900;

    public int $tries = 1;

    public function __construct(public readonly int $backtestRunId) {}

    public function handle(BacktestEngine $engine, BacktestPreflight $preflight, BacktestResultPresenter $presenter): void
    {
        $run = BacktestRun::find($this->backtestRunId);
        // 中止済み・実行済みなら何もしない
        if ($run === null || $run->status !== BacktestRun::STATUS_QUEUED) {
            return;
        }

        $run->touchHeartbeat(['status' => BacktestRun::STATUS_RUNNING, 'started_at' => now()]);

        try {
            $condition = BacktestCondition::fromSnapshot($run->condition_snapshot);
            // 待機中にデータが変わっていないか、実行直前にもう一度確かめる
            $tradingDays = $preflight->tradingDays($condition, $run->start_date, $run->end_date);

            // スクリーニングの母集団：実行するときに選んだ対象（市場か銘柄セット。docs/03 §13）
            $universe = BacktestTarget::codes(BacktestTarget::ofRun($run));

            $lastWrite = 0.0;
            $result = $engine->run(
                $condition,
                new DatabasePriceSource($universe, BacktestTarget::eligibleMarkets(BacktestTarget::ofRun($run)), BacktestTarget::otherCodes(BacktestTarget::ofRun($run))),
                $tradingDays,
                $run->start_date,
                $run->end_date,
                $universe,
                // 銘柄ごとの最終データ日とデータ全体の最新日（上場廃止の判定：暫定 T8）
                DB::table('daily_quotes')->selectRaw('code, max(date) as last_date')->groupBy('code')->pluck('last_date', 'code')->all(),
                (string) DB::table('daily_quotes')->max('date'),
                function (int $processed, int $total) use ($run, &$lastWrite) {
                    // 1 日ごとに DB へ書くと遅くなるので、進捗の保存と中止要求の確認は 1 秒に 1 回（と最初・最後の日）にする
                    if ($processed > 1 && $processed < $total && microtime(true) - $lastWrite < 1.0) {
                        return true;
                    }
                    $lastWrite = microtime(true);
                    $run->touchHeartbeat(['processed_days' => $processed, 'total_days' => $total]);

                    // 画面からの中止要求を判断日の区切りで確かめる
                    return ! BacktestRun::whereKey($run->id)->value('cancel_requested');
                },
            );

            $this->save($run, $result, $presenter);
        } catch (BacktestCancelledException) {
            $run->finish(BacktestRun::STATUS_CANCELLED);
        } catch (BacktestStartException $e) {
            $run->finish(BacktestRun::STATUS_FAILED, $e->getMessage());
        } catch (Throwable $e) {
            Log::error('バックテストの実行に失敗しました', ['backtest_run_id' => $run->id, 'exception' => $e]);
            $run->finish(BacktestRun::STATUS_FAILED, 'バックテストの実行中にエラーが発生しました。詳細はログを確認してください');
        }
    }

    /** 結果を 1 つのトランザクションで保存する（途中で失敗しても中途半端な結果を残さない） */
    private function save(BacktestRun $run, BacktestResult $result, BacktestResultPresenter $presenter): void
    {
        DB::transaction(function () use ($run, $result, $presenter) {
            // 売りは対応する買いの番号を持つので、古い順に 1 件ずつ入れて番号を DB の ID に置き換える
            $ids = [];
            foreach ($result->trades as $index => $trade) {
                $ids[$index] = DB::table('backtest_trades')->insertGetId([
                    'backtest_run_id' => $run->id,
                    'code' => $trade['code'],
                    'side' => $trade['side'],
                    'decision_date' => $trade['decision_date'],
                    'execution_date' => $trade['execution_date'],
                    'timing' => $trade['timing'],
                    'price' => $trade['price'] === null ? null : Num::round($trade['price'], 6),
                    'quantity' => $trade['quantity'],
                    'pnl' => $trade['pnl'] === null ? null : Num::round($trade['pnl'], 6),
                    'reason' => $trade['reason'] === null ? null : json_encode($trade['reason'], JSON_UNESCAPED_UNICODE),
                    'buy_trade_id' => $trade['buy_trade'] === null ? null : $ids[$trade['buy_trade']],
                ]);
            }

            foreach (array_chunk($result->daily, 200) as $chunk) {
                DB::table('backtest_daily')->insert(array_map(fn ($d) => [
                    'backtest_run_id' => $run->id,
                    'date' => $d['date'],
                    'realized_cum' => Num::round($d['realized_cum'], 6),
                    'unrealized' => Num::round($d['unrealized'], 6),
                    'cumulative_pnl' => Num::round($d['cumulative_pnl'], 6),
                    'daily_pnl' => Num::round($d['daily_pnl'], 6),
                    'holding_count' => $d['holding_count'],
                ], $chunk));
            }

            $summary = $result->summary;
            $run->finish(BacktestRun::STATUS_COMPLETED, null, [
                'final_cumulative_pnl' => Num::round($summary['final_cumulative_pnl'], 6),
                'realized_pnl' => Num::round($summary['realized_pnl'], 6),
                'unrealized_pnl' => Num::round($summary['unrealized_pnl'], 6),
                'trade_count' => $summary['trade_count'],
                'win_count' => $summary['win_count'],
                'loss_count' => $summary['loss_count'],
                'missed_buy_count' => $summary['missed_buy_count'],
                'missed_buy_days' => $summary['missed_buy_days'],
            ]);

            // 結果一覧の利回り：保存した売買イベントから、結果詳細と同じ計算で出して保存する
            $run->forceFill($presenter->returnSummary($run))->save();
        });
    }
}

<?php

namespace App\Jobs;

use App\Domain\Backtest\BacktestCondition;
use App\Domain\Backtest\BacktestEngine;
use App\Domain\Backtest\CandidateCsvRow;
use App\Models\BacktestExport;
use App\Models\FetchDate;
use App\Models\SimulationCondition;
use App\Models\Stock;
use App\Services\Backtest\BacktestTarget;
use App\Services\Backtest\BacktestPreflight;
use App\Services\Backtest\BacktestStartException;
use App\Services\Backtest\DatabasePriceSource;
use App\Services\Backtest\TradeNumbers;
use App\Services\Backtest\TradeReasonFormatter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * バックテスト結果の CSV（銘柄ごとの判断と売買の結果）を作る（docs/03 §11）。
 *
 * 「通過したが買わなかった銘柄」は結果に保存していないので、保存済みの条件スナップショットと株価で
 * エンジンをもう一度動かし、判断日ごとの通過銘柄を受け取って 1 行ずつファイルに書く。
 * 売りの結果は、保存済みの売買記録から（判断日・銘柄）→ 買い → 売りの順にたどって同じ行に並べる。
 */
class ExportBacktestCsvJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 900;

    public int $tries = 1;

    public function __construct(public readonly int $exportId) {}

    public function handle(BacktestEngine $engine, BacktestPreflight $preflight, TradeReasonFormatter $reasons): void
    {
        $export = BacktestExport::find($this->exportId);
        if ($export === null || $export->status !== BacktestExport::STATUS_QUEUED) {
            return;
        }
        $export->forceFill(['status' => BacktestExport::STATUS_RUNNING])->save();
        $run = $export->run;
        $handle = null;

        try {
            $condition = BacktestCondition::fromSnapshot($run->condition_snapshot);
            $tradingDays = $preflight->tradingDays($condition, $run->start_date, $run->end_date);
            $universe = BacktestTarget::codes(BacktestTarget::ofRun($run));

            // 保存済みの売買：買いは（判断日・銘柄）で、売りは対応する買いの ID で引けるようにする
            $buys = [];
            $sells = [];
            $numbers = new TradeNumbers($run->id);
            foreach (DB::table('backtest_trades')->where('backtest_run_id', $run->id)->orderBy('id')->cursor() as $t) {
                if (in_array($t->side, ['buy', 'buy_skipped'], true)) {
                    $buys[$t->decision_date.'|'.$t->code] = [
                        // 取引番号は画面と同じ No（2026-11-11。見送りは空欄）
                        'id' => $t->id, 'no' => $numbers->of($t), 'side' => $t->side, 'execution_date' => $t->execution_date, 'price' => $t->price, 'quantity' => (int) $t->quantity,
                    ];
                } elseif (in_array($t->side, ['sell', 'delist'], true) && $t->buy_trade_id !== null) {
                    $sells[$t->buy_trade_id] = [
                        'side' => $t->side, 'decision_date' => $t->decision_date, 'execution_date' => $t->execution_date,
                        'price' => $t->price, 'pnl' => $t->pnl, 'reason' => $reasons->format($t->side, json_decode((string) $t->reason, true)),
                    ];
                }
            }

            $markets = SimulationCondition::MARKETS;
            $stocks = Stock::get(['code', 'name', 'market_code', 'market_name'])->mapWithKeys(fn (Stock $s) => [
                $s->code => ['name' => $s->name, 'market' => $markets[$s->market_code] ?? (string) $s->market_name],
            ])->all();
            $dayIndex = FetchDate::where('status', '!=', FetchDate::STATUS_HOLIDAY)->orderBy('date')->pluck('date')->flip()->all();
            $endIndex = $dayIndex[$run->end_date] ?? null;
            $endCloses = $this->endCloses($run->end_date, $universe);

            $path = "exports/backtest_{$run->id}_".now()->format('YmdHis').'.csv';
            Storage::makeDirectory('exports');
            $handle = fopen(Storage::path($path), 'w');
            fwrite($handle, "\xEF\xBB\xBF"); // BOM：Excel で開いても文字化けしないように
            fputcsv($handle, CandidateCsvRow::headers(), escape: '');

            $rows = 0;
            $matchedBuys = 0;
            $mismatch = false;
            $lastWrite = 0.0;

            $engine->run(
                $condition,
                new DatabasePriceSource($universe, BacktestTarget::eligibleMarkets(BacktestTarget::ofRun($run)), BacktestTarget::otherCodes(BacktestTarget::ofRun($run))),
                $tradingDays,
                $run->start_date,
                $run->end_date,
                $universe,
                DB::table('daily_quotes')->selectRaw('code, max(date) as last_date')->groupBy('code')->pluck('last_date', 'code')->all(),
                (string) DB::table('daily_quotes')->max('date'),
                function (int $processed, int $total) use ($export, &$lastWrite) {
                    if ($processed === 1 || $processed === $total || microtime(true) - $lastWrite >= 1.0) {
                        $lastWrite = microtime(true);
                        $export->forceFill(['processed_days' => $processed, 'total_days' => $total])->save();
                    }

                    return true;
                },
                function (string $date, array $candidates) use ($handle, $condition, $buys, $sells, $stocks, $dayIndex, $endIndex, $endCloses, &$rows, &$matchedBuys, &$mismatch) {
                    // 通過銘柄数には、下位で外した銘柄（decision＝cut、順位なし）を数えない
                    $passCount = count(array_filter($candidates, fn ($c) => $c['decision'] !== 'cut'));
                    foreach ($candidates as $candidate) {
                        $buy = $buys[$date.'|'.$candidate['code']] ?? null;
                        if ($candidate['decision'] === 'buy') {
                            if ($buy === null) {
                                $mismatch = true; // 計算し直すと買うのに、保存済みの記録にない
                            } else {
                                $matchedBuys++;
                            }
                        } elseif ($buy !== null) {
                            $mismatch = true; // 計算し直すと買わないのに、保存済みでは買っている
                            $buy = null;
                        }
                        $sell = $buy !== null ? ($sells[$buy['id']] ?? null) : null;
                        $holdingDays = null;
                        if ($buy !== null && $buy['side'] === 'buy') {
                            $from = $dayIndex[$buy['execution_date']] ?? null;
                            $to = $sell !== null ? ($dayIndex[$sell['execution_date']] ?? null) : $endIndex;
                            $holdingDays = $from !== null && $to !== null ? $to - $from : null;
                        }

                        fputcsv($handle, CandidateCsvRow::values(
                            $condition, $date, $passCount, $candidate,
                            $stocks[$candidate['code']] ?? ['name' => '', 'market' => ''],
                            $buy, $sell, $holdingDays, $endCloses[$candidate['code']] ?? null,
                        ), escape: '');
                        $rows++;
                    }
                },
            );
            fclose($handle);
            $handle = null;

            // 保存済みの買いの数と、計算し直して見つかった買いの数が合うか
            if ($matchedBuys !== count($buys)) {
                $mismatch = true;
            }

            // 作り直したときは、同じ結果の古い CSV を消してディスクを圧迫しないようにする
            foreach (BacktestExport::where('backtest_run_id', $run->id)->where('id', '<', $export->id)->whereNotNull('path')->get() as $old) {
                Storage::delete($old->path);
                $old->forceFill(['path' => null])->save();
            }

            $export->forceFill([
                'status' => BacktestExport::STATUS_COMPLETED,
                'path' => $path,
                'row_count' => $rows,
                'mismatch' => $mismatch,
                'finished_at' => now(),
            ])->save();
        } catch (Throwable $e) {
            if ($handle !== null) {
                fclose($handle);
            }
            Log::error('CSV の出力に失敗しました', ['backtest_export_id' => $export->id, 'exception' => $e]);
            $export->forceFill([
                'status' => BacktestExport::STATUS_FAILED,
                'error_message' => $e instanceof BacktestStartException
                    ? $e->getMessage()
                    : 'CSV の作成中にエラーが発生しました。詳細はログを確認してください',
                'finished_at' => now(),
            ])->save();
        }
    }

    /**
     * 終了日の終値（終了日にデータがなければ直近の終値）。売っていない銘柄の評価に使う
     *
     * @param  list<string>  $codes
     * @return array<string, string>
     */
    private function endCloses(string $endDate, array $codes): array
    {
        $closes = [];
        foreach (array_chunk($codes, 500) as $chunk) {
            $latest = DB::table('daily_quotes')->whereIn('code', $chunk)->where('date', '<=', $endDate)->whereNotNull('adj_close')
                ->groupBy('code')->selectRaw('code, max(date) as last_date');
            foreach (DB::table('daily_quotes as q')->joinSub($latest, 'l', fn ($j) => $j->on('q.code', '=', 'l.code')->on('q.date', '=', 'l.last_date'))->get(['q.code', 'q.adj_close']) as $row) {
                $closes[$row->code] = (string) $row->adj_close;
            }
        }

        return $closes;
    }
}

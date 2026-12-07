<?php

namespace App\Jobs;

use App\Domain\MarketData\MarketHistory;
use App\Domain\Metrics\DailyMetricsCalculator;
use App\Domain\Metrics\DailyMetricsTable;
use App\Domain\Metrics\RecalcPlan;
use App\Models\MetricsRun;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * 事前計算の値（daily_metrics）を作る（docs/03 §14）。銘柄ごとに日足を読み、DailyMetricsCalculator で計算して入れる。進み具合は metrics_runs に書く。
 * - full：すべて作り直す（別の表に作ってから入れ替える）
 * - changed：前回の事前計算のあとに日足が入った・直された銘柄だけ、計算し直す日（RecalcPlan）より後の行を入れ替える（2026-11-18）
 */
class BuildDailyMetricsJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 3600;

    public int $tries = 1;

    /** 作り直しの途中の表（できたら daily_metrics と入れ替える） */
    private const WORK_TABLE = 'daily_metrics_building';

    /** 1 回の INSERT に入れる行数（SQLite の値の数の上限 32,766 ÷ 列数 約 75 より少なく） */
    private const INSERT_CHUNK = 400;

    public function __construct(public readonly int $metricsRunId) {}

    public function handle(DailyMetricsCalculator $calculator): void
    {
        $run = MetricsRun::find($this->metricsRunId);
        if ($run === null || ! $run->isRunning()) {
            return;
        }

        if ($run->mode === MetricsRun::MODE_CHANGED) {
            $this->buildChanged($run, $calculator);

            return;
        }

        try {
            $codes = DB::table('daily_quotes')->whereNotNull('adj_close')->distinct()->orderBy('code')->pluck('code')->all();
            $run->forceFill(['total_stocks' => count($codes), 'processed_stocks' => 0, 'heartbeat_at' => now()])->save();

            // 別の表に作り、全部できてから入れ替える（途中で失敗しても前の表がそのまま残り、作っている間も前の表で集計できる）
            Schema::dropIfExists(self::WORK_TABLE);
            DailyMetricsTable::create(self::WORK_TABLE);
            $rows = 0;
            $lastWrite = 0.0;
            foreach (array_chunk($codes, 50) as $chunk) {
                // 50 銘柄ずつ、先に読んで計算してから、1 つのトランザクションでまとめて入れる
                // （書き込みのトランザクションを短くして、画面などほかの書き込みを待たせないため）
                $computed = [];
                foreach ($chunk as $code) {
                    $computed[$code] = $this->withMarket($code, $calculator->calculate($this->quotes($code)));
                }
                DB::transaction(function () use ($computed, &$rows) {
                    foreach ($computed as $code => $metrics) {
                        foreach (array_chunk($metrics, self::INSERT_CHUNK) as $part) {
                            DB::table(self::WORK_TABLE)->insert(array_map(fn ($m) => ['code' => $code] + $m, $part));
                        }
                        $rows += count($metrics);
                    }
                });
                $run->processed_stocks += count($chunk);
                if (microtime(true) - $lastWrite >= 1.0) {
                    $lastWrite = microtime(true);
                    $run->forceFill(['heartbeat_at' => now()])->save();
                }
            }

            DB::transaction(function () {
                Schema::drop(DailyMetricsTable::NAME);
                Schema::rename(self::WORK_TABLE, DailyMetricsTable::NAME);
            });

            $run->forceFill(['status' => MetricsRun::STATUS_COMPLETED, 'row_count' => $rows, 'finished_at' => now(), 'heartbeat_at' => now()])->save();
        } catch (Throwable $e) {
            Schema::dropIfExists(self::WORK_TABLE);
            Log::error('事前計算に失敗しました', ['metrics_run_id' => $run->id, 'exception' => $e]);
            $run->forceFill(['status' => MetricsRun::STATUS_FAILED, 'error_message' => '事前計算でエラーが発生しました。詳細はログを確認してください', 'finished_at' => now()])->save();
        }
    }

    /** 必要な行だけ計算し直す。銘柄ごとに「計算し直す日より後を消して入れる」を 1 つのトランザクションで行う（途中で失敗しても、その銘柄は前の値のまま） */
    private function buildChanged(MetricsRun $run, DailyMetricsCalculator $calculator): void
    {
        try {
            $plan = self::plan();
            $run->forceFill(['total_stocks' => count($plan), 'processed_stocks' => 0, 'heartbeat_at' => now()])->save();
            $rows = 0;
            $lastWrite = 0.0;
            foreach ($plan as $code => $from) {
                $metrics = $this->withMarket($code, $calculator->calculate($this->quotes($code), $from));
                DB::transaction(function () use ($code, $from, $metrics) {
                    DB::table(DailyMetricsTable::NAME)->where('code', $code)->where('date', '>=', $from)->delete();
                    foreach (array_chunk($metrics, self::INSERT_CHUNK) as $part) {
                        DB::table(DailyMetricsTable::NAME)->insert(array_map(fn ($m) => ['code' => $code] + $m, $part));
                    }
                });
                $rows += count($metrics);
                $run->processed_stocks++;
                if (microtime(true) - $lastWrite >= 1.0) {
                    $lastWrite = microtime(true);
                    $run->forceFill(['heartbeat_at' => now()])->save();
                }
            }
            $run->forceFill(['status' => MetricsRun::STATUS_COMPLETED, 'row_count' => $rows, 'finished_at' => now(), 'heartbeat_at' => now()])->save();
        } catch (Throwable $e) {
            Log::error('事前計算（必要な行だけ）に失敗しました', ['metrics_run_id' => $run->id, 'exception' => $e]);
            $run->forceFill(['status' => MetricsRun::STATUS_FAILED, 'error_message' => '事前計算でエラーが発生しました。詳細はログを確認してください', 'finished_at' => now()])->save();
        }
    }

    /**
     * 銘柄ごとの計算し直す日。前回の事前計算（完了したもの）を始めた時刻より後に日足が入った・直された銘柄が対象。
     * 前回がなければ null（すべて作り直す必要がある）
     *
     * @return array<string, string>|null
     */
    public static function plan(): ?array
    {
        $since = MetricsRun::where('status', MetricsRun::STATUS_COMPLETED)->latest('id')->value('started_at');
        if ($since === null) {
            return null;
        }
        $changed = DB::table('daily_quotes')->where('updated_at', '>=', $since)->whereNotNull('adj_close')
            ->groupBy('code')->selectRaw('code, MIN(date) AS d')->pluck('d', 'code')->all();
        // 結果の列が決まっていない行：どれかが空、またはトレーリングで未決済（未決済の利回りは最後の終値で出しているので、毎日変わる）
        $open = implode(' OR ', array_map(fn ($p) => "result_tr{$p}_open = 1", DailyMetricsCalculator::TRAILING));
        $unfinished = [];
        foreach (array_chunk(array_keys($changed), 500) as $codes) {
            $unfinished += DB::table(DailyMetricsTable::NAME)->whereIn('code', $codes)
                ->whereRaw("(result_ret1 IS NULL OR result_ret60 IS NULL OR result_max20 IS NULL OR {$open})")
                ->groupBy('code')->selectRaw('code, MIN(date) AS d')->pluck('d', 'code')->all();
        }

        return RecalcPlan::from($changed, $unfinished);
    }

    /** 行にその日の市場区分（stock_market_periods）を入れる。履歴がない銘柄は null */
    private function withMarket(string $code, array $metrics): array
    {
        $periods = DB::table('stock_market_periods')->where('code', $code)->orderBy('start_date')->get(['market_code', 'start_date'])
            ->map(fn ($p) => (array) $p)->all();
        $markets = MarketHistory::marketsOn($periods, array_column($metrics, 'date'));

        return array_map(fn ($m) => $m + ['market_code' => $markets[$m['date']]], $metrics);
    }

    /** 1 銘柄の日足（調整後）。終値のない日は入れない */
    private function quotes(string $code): array
    {
        $num = fn ($v) => $v === null ? null : (float) $v;

        return DB::table('daily_quotes')->where('code', $code)->whereNotNull('adj_close')->orderBy('date')
            ->get(['date', 'adj_open', 'adj_high', 'adj_low', 'adj_close', 'adj_volume'])
            ->map(fn ($q) => [
                'date' => $q->date, 'open' => $num($q->adj_open), 'high' => $num($q->adj_high), 'low' => $num($q->adj_low),
                'close' => (float) $q->adj_close, 'volume' => $num($q->adj_volume),
            ])->all();
    }
}

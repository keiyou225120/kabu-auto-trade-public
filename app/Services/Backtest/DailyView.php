<?php

namespace App\Services\Backtest;

use App\Domain\Backtest\BacktestCondition;
use App\Domain\Backtest\BacktestEngine;
use App\Domain\Backtest\Num;
use App\Domain\MarketData\Decimal;
use App\Models\BacktestRun;
use App\Models\FetchDate;
use App\Models\SimulationCondition;
use App\Models\Stock;
use App\Support\Format;
use Illuminate\Support\Facades\DB;

/**
 * 結果詳細の「日ごとの様子」（docs/04 §16）：選んだ日 D に約定した売買と、その前の営業日 P の判断（候補のランキング）を 1 つの表にする。
 *
 * - 順位・点数：エンジンを「開始日 P・終了日 D」で動かし、P の判断のときにスクリーニングを通った銘柄を受け取る（CSV 出力と同じ仕組み）。
 *   保有はゼロから始まるので、エンジンの買い・売りの判定は使わず、順位と点数だけを使う
 * - 保有・約定：保存済みの売買イベントから、P の判断の時点で持っていた銘柄と、D に約定した売買を出す
 * - 見送りの理由：エンジンと同じ決まり（保有中 → 株価の上限・下限 → 株数 0 → 枠がいっぱい）で付ける
 */
final class DailyView
{
    /** 候補を最初に出す件数（保有・約定のある行は件数に関係なく出す） */
    public const DEFAULT_LIMIT = 10;

    public function __construct(
        private readonly BacktestEngine $engine,
        private readonly BacktestPreflight $preflight,
        private readonly TradeReasonFormatter $reasons,
    ) {}

    /**
     * @return array<string, mixed>|null 選んだ日がこの結果の期間にない（日ごとの記録がない）なら null
     */
    public function forDate(BacktestRun $run, string $date, bool $all = false): ?array
    {
        $days = DB::table('backtest_daily')->where('backtest_run_id', $run->id)->orderBy('date')->get(['date', 'realized_cum', 'unrealized', 'daily_pnl', 'holding_count']);
        $index = $days->search(fn ($d) => $d->date === $date);
        if ($index === false) {
            return null;
        }
        $today = $days[$index];
        $before = $index > 0 ? $days[$index - 1] : null;
        // 判断日 P：選んだ日の前の営業日。開始日には前の判断がない（エンジンは開始日から判断する）
        $decisionDate = $before?->date;

        $condition = BacktestCondition::fromSnapshot($run->condition_snapshot);
        $trades = DB::table('backtest_trades')->where('backtest_run_id', $run->id)->orderBy('id')->get();
        $closeOf = $trades->whereIn('side', ['sell', 'delist'])->whereNotNull('buy_trade_id')->keyBy('buy_trade_id');

        $candidates = $decisionDate === null ? [] : $this->candidates($run, $condition, $decisionDate, $date);
        $held = $decisionDate === null ? collect() : $this->heldAt($trades, $closeOf, $decisionDate);
        $executed = $trades->where('execution_date', $date)->groupBy('code');
        $numbers = new TradeNumbers($run->id);

        $closes = $this->closesOn($date, array_unique([...$held->pluck('code')->all(), ...array_keys($candidates)]));
        $names = Stock::whereIn('code', array_unique([...$held->pluck('code')->all(), ...array_keys($candidates), ...$executed->keys()->all()]))->pluck('name', 'code');
        $dayIndex = FetchDate::where('status', '!=', FetchDate::STATUS_HOLIDAY)->orderBy('date')->pluck('date')->flip()->all();

        // 1 銘柄 1 行。保有中の銘柄は、P の時点で持っていた買い（同じ銘柄を 2 回買うことはない）
        $rows = [];
        foreach (array_unique([...$held->pluck('code')->all(), ...array_keys($candidates), ...$executed->keys()->all()]) as $code) {
            $candidate = $candidates[$code] ?? null;
            $lot = $held->firstWhere('code', $code);
            $moves = [];
            foreach ($executed->get($code, collect()) as $t) {
                $moves[] = $this->move($t) + ['no' => $numbers->of($t)];
            }
            // 売らずに持ち続けた（D の終わりにも持っている）なら「保有中」
            $stillHeld = $lot !== null && ! ($closeOf->has($lot->id) && $closeOf[$lot->id]->execution_date <= $date);
            if ($stillHeld) {
                $close = $closes[$code] ?? null;
                $price = Decimal::normalize($lot->price, 6);
                $moves[] = [
                    'kind' => 'held',
                    'no' => $numbers->of($lot),
                    'label' => '保有中',
                    'pnl' => $close === null ? null : bcmul(bcsub($close, $price, 6), (string) $lot->quantity, 6),
                    'detail' => isset($dayIndex[$date], $dayIndex[$lot->execution_date]) ? ($dayIndex[$date] - $dayIndex[$lot->execution_date]).' 日目（'.Format::date($lot->execution_date).' に買った）' : '',
                ];
            }
            if ($moves === [] && $candidate !== null) {
                $moves[] = $this->skip($condition, $candidate, $lot !== null);
            }

            $rows[] = [
                'code' => $code,
                'name' => $names[$code] ?? '',
                'rank' => $candidate['rank'] ?? null,
                'score' => $candidate['score'] ?? null,
                'rates' => array_map(fn ($rate) => Num::round($rate, 3), $candidate['rates'] ?? []),
                'volume_ratio' => isset($candidate['volume_ratio']) ? Num::round($candidate['volume_ratio'], 2) : null,
                'volatility' => isset($candidate['volatility']) ? Num::round($candidate['volatility'], 2) : null,
                'decision_close' => $candidate['close'] ?? null,
                'held' => $lot !== null,
                'moves' => $moves,
            ];
        }

        // 並び：保有中で圏外の銘柄が先、その後に順位の順。約定だけの行（P に持っていない圏外の銘柄。上場廃止など）は最後
        usort($rows, fn ($a, $b) => [$this->group($a), $a['rank'] ?? PHP_INT_MAX, $a['code']] <=> [$this->group($b), $b['rank'] ?? PHP_INT_MAX, $b['code']]);

        $total = count($rows);
        if (! $all) {
            $shown = 0;
            $rows = array_values(array_filter($rows, function ($row) use (&$shown) {
                $important = $row['held'] || array_filter($row['moves'], fn ($m) => $m['kind'] !== 'skip') !== [];

                return $important || ++$shown <= self::DEFAULT_LIMIT;
            }));
        }

        $previous = $before === null ? null : [Decimal::normalize($before->realized_cum, 6), Decimal::normalize($before->unrealized, 6)];

        return [
            'date' => $date,
            'decision_date' => $decisionDate,
            'previous_date' => $before?->date,
            'next_date' => $days[$index + 1]->date ?? null,
            'daily_pnl' => Decimal::normalize($today->daily_pnl, 6),
            'realized_change' => $previous === null ? Decimal::normalize($today->realized_cum, 6) : bcsub(Decimal::normalize($today->realized_cum, 6), $previous[0], 6),
            'unrealized_change' => $previous === null ? Decimal::normalize($today->unrealized, 6) : bcsub(Decimal::normalize($today->unrealized, 6), $previous[1], 6),
            'holding_count' => (int) $today->holding_count,
            'free_slots' => max(0, $condition->targetHoldings - (int) $today->holding_count),
            'passed_count' => count($candidates),
            'rows' => $rows,
            'total_rows' => $total,
            'truncated' => count($rows) < $total,
            'periods' => array_map(fn ($ma) => (int) $ma['period'], $run->condition_snapshot['buy_mas'] ?? []),
            // 出来高倍率は、条件で使うときと、並べ方が出来高倍率のときに出す
            'uses_volume' => $condition->volumePeriod() !== null,
            'score_label' => SimulationCondition::scoreLabel($run->condition_snapshot),
            'score_is_yen' => $condition->scoreSource === BacktestCondition::SCORE_TURNOVER,
            'uses_volatility' => $condition->buyVolatility !== null,
        ];
    }

    /**
     * P の判断のときにスクリーニングを通った銘柄（銘柄コード => 順位・点数・上昇率・終値）
     *
     * @return array<string, array<string, mixed>>
     */
    private function candidates(BacktestRun $run, BacktestCondition $condition, string $decisionDate, string $date): array
    {
        // 実行したときと同じ営業日の並びから、P の判断に必要な遡りの日 〜 D を切り出す
        $tradingDays = $this->preflight->tradingDays($condition, $run->start_date, $run->end_date);
        $p = array_search($decisionDate, $tradingDays, true);
        $d = array_search($date, $tradingDays, true);
        $from = max(0, $p - $condition->lookbackDays());
        $window = array_slice($tradingDays, $from, $d - $from + 1);

        $universe = BacktestTarget::codes(BacktestTarget::ofRun($run));
        $found = [];
        $this->engine->run(
            $condition, new DatabasePriceSource($universe, BacktestTarget::eligibleMarkets(BacktestTarget::ofRun($run)), BacktestTarget::otherCodes(BacktestTarget::ofRun($run))), $window, $decisionDate, $date, $universe, [], $date,
            null,
            function (string $day, array $candidates) use ($decisionDate, &$found) {
                if ($day === $decisionDate) {
                    $found = array_column($candidates, null, 'code');
                }
            },
        );

        return $found;
    }

    /** P の判断の時点で持っていた買い（P までに約定し、P より後に売りを決めた・まだ売っていない） */
    private function heldAt($trades, $closeOf, string $decisionDate)
    {
        return $trades->where('side', 'buy')->filter(function ($buy) use ($closeOf, $decisionDate) {
            if ($buy->execution_date > $decisionDate) {
                return false;
            }
            $close = $closeOf[$buy->id] ?? null;
            if ($close === null) {
                return true;
            }

            // 売り：判断日が P より後なら、P の判断のときはまだ持っている（日中の利確・損切りは判断日＝約定日）。
            // 上場廃止：最終データ日（約定日）までは持っている
            return $close->side === 'delist' ? $close->execution_date >= $decisionDate : $close->decision_date > $decisionDate;
        })->values();
    }

    /** D に約定した売買 1 件を「この日の動き」にする */
    private function move(object $t): array
    {
        $reason = json_decode((string) $t->reason, true);

        return match ($t->side) {
            'buy' => ['kind' => 'buy', 'label' => '買った', 'pnl' => null, 'price' => Decimal::normalize($t->price, 6), 'quantity' => (int) $t->quantity, 'detail' => ''],
            'buy_skipped' => ['kind' => 'skip', 'label' => '見送り：約定できず', 'pnl' => null, 'detail' => $this->reasons->format('buy_skipped', $reason)],
            'sell', 'delist' => ['kind' => 'sell', 'label' => $t->timing === BacktestEngine::TIMING_INTRADAY ? '売った（日中）' : '売った', 'pnl' => Decimal::normalize($t->pnl, 6), 'price' => Decimal::normalize($t->price, 6), 'detail' => $this->reasons->format($t->side, $reason)],
            'sell_skipped' => ['kind' => 'skip', 'label' => '売れず（保有を続ける）', 'pnl' => null, 'detail' => $this->reasons->format('sell_skipped', $reason)],
            default => ['kind' => 'skip', 'label' => $t->side, 'pnl' => null, 'detail' => ''],
        };
    }

    /** 条件を通ったのに買わなかった理由（エンジンの decide() と同じ順で判定する） */
    private function skip(BacktestCondition $condition, array $candidate, bool $held): array
    {
        $close = $candidate['close'];
        $label = match (true) {
            $held => '保有中',
            Num::compare($close, (string) $condition->priceMax) > 0 => '見送り：株価が上限より上',
            $condition->priceMin !== null && Num::compare($close, (string) $condition->priceMin) < 0 => '見送り：株価が下限より下',
            100 * (int) bcdiv((string) $condition->budgetPerStock(), bcmul($close, '100', Num::SCALE), 0) <= 0 => '見送り：株数 0',
            default => '見送り：枠がいっぱい',
        };

        return ['kind' => 'skip', 'label' => $label, 'pnl' => null, 'detail' => ''];
    }

    /** 表の並びのまとまり：0＝保有中で圏外、1＝条件を通った銘柄、2＝それ以外（約定だけの行） */
    private function group(array $row): int
    {
        return match (true) {
            $row['rank'] !== null => 1,
            $row['held'] => 0,
            default => 2,
        };
    }

    /** @return array<string, string> D の終値（含み損益の計算用） */
    private function closesOn(string $date, array $codes): array
    {
        $closes = [];
        foreach (array_chunk(array_values($codes), 500) as $chunk) {
            foreach (DB::table('daily_quotes')->where('date', $date)->whereIn('code', $chunk)->whereNotNull('adj_close')->get(['code', 'adj_close']) as $row) {
                $closes[$row->code] = Decimal::normalize($row->adj_close, 6);
            }
        }

        return $closes;
    }
}

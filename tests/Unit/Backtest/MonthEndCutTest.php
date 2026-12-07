<?php

namespace Tests\Unit\Backtest;

use App\Domain\Backtest\BacktestCondition;
use App\Domain\Backtest\BacktestEngine;
use App\Domain\Backtest\BottomCut;
use App\Domain\Backtest\PriceHistory;
use PHPUnit\Framework\TestCase;
use Tests\Support\ArrayPriceSource;

/**
 * 第4弾の候補をアプリで確かめる（2026-11-19、docs/02・03）：月末だけの判断、下位○%を外す、売買代金の N 日平均、株価の範囲を先に調整前で
 */
class MonthEndCutTest extends TestCase
{
    public function test_市場の営業日で数える物差しは値がない日をまたいでも同じ日を指す(): void
    {
        $h = new PriceHistory([], dayWindow: 253);
        foreach (range(0, 260) as $day) {
            if ($day === 5) {
                continue; // この銘柄だけデータがない日（売買停止など）
            }
            $h->push((string) (100 + $day), null, (string) (1000 * ($day + 1)), $day);
        }
        $this->assertEqualsWithDelta(360 / 339 - 1, $h->return1m(260), 1e-12);   // 21 営業日前＝239 日目
        $this->assertEqualsWithDelta(339 / 108 - 1, $h->momentum12_1(260), 1e-12); // 252 日前＝8 日目、21 日前＝239 日目
        $this->assertSame(0.0, $h->high52(260));                                  // 当日がいちばん高い
        $this->assertNull($h->momentum12_1(257));                                  // 252 日前＝5 日目は値がない
        $this->assertEqualsWithDelta(1000 * (242 + 261) / 2, $h->turnoverAverage(260, 20, 15), 1e-6); // 241〜260 日目の平均
    }

    public function test_下位は値がある銘柄の中で数え同じ値は銘柄コード順でどれか1つで外す(): void
    {
        $out = BottomCut::excluded([
            'a' => ['10' => 1.0, '20' => 1.0, '30' => 3.0, '40' => null, '50' => 5.0],
            'b' => ['10' => 9.0, '20' => 9.0, '30' => 9.0, '40' => 0.5, '50' => 9.0],
        ], '30');
        // a：値がある 4 銘柄の 30% ＝ 1 銘柄（同じ値 1.0 は銘柄コードの小さい 10）。b：5 銘柄の 30% ＝ 1 銘柄（40）
        $this->assertSame(['10' => ['a'], '40' => ['b']], $out);
    }

    public function test_月末だけ判断し下位を外して売買代金の平均で並べ株価の範囲は調整前で先に当てる(): void
    {
        // 2025-01-01 から 30 営業日（1 月は 22 日、2 月は 8 日）
        $days = [];
        for ($d = new \DateTimeImmutable('2025-01-01'); count($days) < 30; $d = $d->modify('+1 day')) {
            if ((int) $d->format('N') <= 5) {
                $days[] = $d->format('Y-m-d');
            }
        }
        $flat = fn (float $close, float $turnover, ?float $raw = null) => array_map(fn ($i) => [$close - 0.5, $close, null, null, 100, $turnover, $raw ?? $close], range(0, 29));
        $series = [
            '10010' => $flat(500, 9_000_000),        // 売買代金がいちばん多いが、1 か月で下がった（下位で外す）
            '20020' => $flat(500, 5_000_000),        // 2 番目 → 買う
            '30030' => $flat(500, 7_000_000, 4000),  // 調整前の終値が範囲外（先に外す）
            '40040' => $flat(500, 1_000_000),
        ];
        foreach (range(0, 29) as $i) {
            $series['10010'][$i][1] = 500 - $i; // 毎日下がる
            $series['10010'][$i][0] = 500 - $i - 0.5;
            $series['10010'][$i][6] = 500 - $i;
        }
        $condition = BacktestCondition::fromSnapshot([
            'capital' => 100_000, 'target_holdings' => 1, 'buy_timing' => 'open', 'sell_timing' => 'open',
            'buy_mas' => [], 'buy_relations' => [], 'price_max' => 1000, 'price_min' => 200,
            'score_source' => 'turnover', 'score_period' => 20, 'score_order' => 'desc',
            'sell_rank_enabled' => true, 'sell_rank_n' => 1,
            'decision_frequency' => 'month_end', 'cut_factors' => ['ret1m'], 'cut_pct' => '40', 'price_filter' => 'before_raw',
        ]);
        $this->assertSame(21, $condition->lookbackDays());
        $source = new ArrayPriceSource($days, $series);
        $decisions = [];
        $result = (new BacktestEngine)->run($condition, $source, $days, $days[21], $days[29], array_keys($series), $source->lastDataDates(), $source->latestDataDate(),
            onCandidates: function (string $d, array $rows) use (&$decisions) {
                $decisions[$d] = array_map(fn ($r) => [$r['code'], $r['rank'], $r['decision']], $rows);
            });

        // 判断は 1 月の最後の営業日（1/31）だけ。2 月の最終日は期間の終わりなので判断しない
        $this->assertSame(['2025-01-31'], array_keys($decisions));
        // 30030 は調整前の終値で先に外れる。残り 3 銘柄の 1 か月の上がり方の下から 40%（3 × 0.4 ＝ 1.2 → 1 銘柄）で 10010 を外す。
        // 残りを売買代金の 20 営業日平均の高い順に並べ、20020 を買う（外した銘柄は順位なしで渡す）
        $this->assertSame([['20020', 1, 'buy'], ['40040', 2, 'skip'], ['10010', null, 'cut']], $decisions['2025-01-31']);
        $this->assertSame([['2025-02-03', 'buy', '20020']], array_map(fn ($t) => [$t['execution_date'], $t['side'], $t['code']], $result->trades));
    }
}

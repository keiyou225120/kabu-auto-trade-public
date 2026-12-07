<?php

namespace Tests\Unit\Backtest;

use App\Domain\Backtest\BacktestCondition;
use App\Domain\Backtest\Num;
use App\Domain\Backtest\PriceHistory;
use App\Domain\Backtest\Screener;
use PHPUnit\Framework\TestCase;

class ScreenerTest extends TestCase
{
    private function condition(array $buyMas, array $relations = [], array $crosses = [], array $extra = []): BacktestCondition
    {
        return BacktestCondition::fromSnapshot([
            'capital' => 1_000_000, 'target_holdings' => 5, 'buy_timing' => 'open', 'sell_timing' => 'open',
            'buy_mas' => $buyMas, 'buy_relations' => $relations, 'buy_crosses' => $crosses, 'price_max' => 2000, 'price_min' => null,
            'sell_rank_enabled' => true, 'sell_rank_n' => 10,
        ] + $extra);
    }

    /** 条件に合わせて履歴を作る（終値と出来高の組を積む） */
    private function historyFor(BacktestCondition $condition, array $rows): PriceHistory
    {
        $history = $condition->newHistory();
        foreach ($rows as [$close, $volume]) {
            $history->push((string) $close, $volume === null ? null : (string) $volume);
        }

        return $history;
    }

    private function history(array $periods, array $closes, array $crosses = []): PriceHistory
    {
        $history = new PriceHistory($periods, $crosses);
        foreach ($closes as $close) {
            $history->push((string) $close);
        }

        return $history;
    }

    public function test_最低上昇率とちょうど等しければ通過し下回れば不通過(): void
    {
        // MA2 の上昇率：MA(当日) = 102、MA(前日) = 100 → 2%
        $history = $this->history([2], [100, 100, 104]);

        $this->assertNotNull((new Screener($this->condition([['period' => 2, 'min_rate' => '2', 'weight' => '1']])))->screen($history));
        $this->assertNull((new Screener($this->condition([['period' => 2, 'min_rate' => '2.0000001', 'weight' => '1']])))->screen($history));
    }

    public function test_マイナスの最低上昇率なら下落中でも通過する(): void
    {
        $history = $this->history([2], [100, 100, 98]); // −1%
        $screener = new Screener($this->condition([['period' => 2, 'min_rate' => '-1', 'weight' => '1']]));

        $this->assertSame('-1.00', $screener->screen($history)['score']);
    }

    public function test_上下関係は厳密に大きいときだけ通過する(): void
    {
        $buyMas = [['period' => 2, 'min_rate' => '-100', 'weight' => '1'], ['period' => 3, 'min_rate' => '-100', 'weight' => '1']];
        $relation = [['a' => 2, 'b' => 3]];

        // MA2 = 101、MA3 = 101（等しい）→ 不通過
        $this->assertNull((new Screener($this->condition($buyMas, $relation)))->screen($this->history([2, 3], [99, 101, 101, 101])));
        // MA2 = 102、MA3 = 101.33… → 通過
        $this->assertNotNull((new Screener($this->condition($buyMas, $relation)))->screen($this->history([2, 3], [99, 100, 101, 103])));
    }

    public function test_上下関係に株価を使える(): void
    {
        $buyMas = [['period' => 2, 'min_rate' => '-100', 'weight' => '1']];

        // 株価 104 ＞ MA2 102 → 通過、株価 100 ＜ MA2 102 → 不通過
        $this->assertNotNull((new Screener($this->condition($buyMas, [['a' => 'price', 'b' => 2]])))->screen($this->history([2], [100, 100, 104])));
        $this->assertNull((new Screener($this->condition($buyMas, [['a' => 'price', 'b' => 2]])))->screen($this->history([2], [100, 104, 100])));
        // MA2 ＞ 株価 の向きも書ける
        $this->assertNotNull((new Screener($this->condition($buyMas, [['a' => 2, 'b' => 'price']])))->screen($this->history([2], [100, 104, 100])));
    }

    public function test_抜けてから○日以内だけ通過する(): void
    {
        $buyMas = [['period' => 2, 'min_rate' => '-100', 'weight' => '1']];
        // 株価が MA2 を d3 に抜け、d4・d5 も上のまま（d5 が抜けて 3 日目）
        $closes = [100, 100, 104, 105, 106];

        foreach ([2 => false, 3 => true, 4 => true] as $days => $passes) {
            $crosses = [['x' => 'price', 'y' => 2, 'days' => $days]];
            $result = (new Screener($this->condition($buyMas, [], $crosses)))->screen($this->history([2], $closes, $crosses));
            $this->assertSame($passes, $result !== null, "{$days} 日以内");
        }
    }

    public function test_抜け条件が複数ならすべて満たすときだけ通過する(): void
    {
        $buyMas = [['period' => 2, 'min_rate' => '-100', 'weight' => '1'], ['period' => 3, 'min_rate' => '-100', 'weight' => '1']];
        // 株価は d4 に MA2 を抜けた（1 日目）。MA2 は MA3 を抜けていない（ずっと等しい → d4 に抜ける）
        $closes = [100, 100, 100, 106];
        $crosses = [['x' => 'price', 'y' => 2, 'days' => 1], ['x' => 2, 'y' => 3, 'days' => 1]];
        $this->assertNotNull((new Screener($this->condition($buyMas, [], $crosses)))->screen($this->history([2, 3], $closes, $crosses)));

        // 2 件目を「MA3 が MA2 を上に抜けた」にすると満たさない
        $crosses[1] = ['x' => 3, 'y' => 2, 'days' => 1];
        $this->assertNull((new Screener($this->condition($buyMas, [], $crosses)))->screen($this->history([2, 3], $closes, $crosses)));
    }

    public function test_高値を初めて更新してから○日以内だけ通過する(): void
    {
        $buyMas = [['period' => 2, 'min_rate' => '-100', 'weight' => '1']];
        // N=3。d5 に初めて更新し、d6 が 2 日目
        $rows = [[100, null], [102, null], [101, null], [99, null], [105, null], [104, null]];

        foreach ([1 => false, 2 => true] as $days => $passes) {
            $condition = $this->condition($buyMas, extra: ['buy_breakout' => ['period' => 3, 'days' => $days]]);
            $this->assertSame($passes, (new Screener($condition))->screen($this->historyFor($condition, $rows)) !== null, "{$days} 日以内");
        }
    }

    public function test_出来高倍率の最低倍率と点数の元(): void
    {
        $buyMas = [['period' => 2, 'min_rate' => '-100', 'weight' => '1']];
        // 出来高倍率 ＝ 3000 ÷ ((1000 + 1000) ÷ 2) ＝ 3 倍
        $rows = [[100, 1000], [100, 1000], [104, 3000]];

        $atLeast = fn (?string $min, string $source = 'ma_rate') => $this->condition($buyMas, extra: ['buy_volume' => ['period' => 2, 'min_ratio' => $min], 'score_source' => $source]);
        $this->assertNotNull((new Screener($atLeast('3')))->screen($this->historyFor($atLeast('3'), $rows)));
        $this->assertNull((new Screener($atLeast('3.01')))->screen($this->historyFor($atLeast('3.01'), $rows)));

        // 点数の元：MA 上昇率（MA2 は 100 → 102 で 2%）か、出来高倍率（3）
        $byMa = (new Screener($atLeast(null)))->screen($this->historyFor($atLeast(null), $rows));
        $byVolume = (new Screener($atLeast(null, 'volume_ratio')))->screen($this->historyFor($atLeast(null, 'volume_ratio'), $rows));
        $this->assertSame(['2.00', '3.00'], [$byMa['score'], $byVolume['score']]);
        $this->assertSame(0, bccomp('3', $byVolume['volume_ratio'], 10));
    }

    public function test_出来高倍率を計算できない銘柄は通過しない(): void
    {
        $condition = $this->condition([['period' => 2, 'min_rate' => '-100', 'weight' => '1']], extra: ['buy_volume' => ['period' => 2, 'min_ratio' => null]]);

        $this->assertNull((new Screener($condition))->screen($this->historyFor($condition, [[100, 1000], [100, null], [104, 3000]])));
    }

    public function test_履歴不足の銘柄は通過しない(): void
    {
        $screener = new Screener($this->condition([['period' => 5, 'min_rate' => '-100', 'weight' => '1']]));

        $this->assertNull($screener->screen($this->history([5], [100, 101, 102, 103, 104])));
    }

    public function test_点数は合計に対して1回だけ0方向に切り捨てる(): void
    {
        $this->assertSame('12.34', Num::truncate('12.3456', 2));
        $this->assertSame('-1.23', Num::truncate('-1.239', 2));
        $this->assertSame('5.10', Num::truncate('5.1', 2));

        // MA2 の上昇率 1/3 % ＝ 0.3333…。係数 3 を掛けると 0.9999…9 → 0.99（上昇率の段階で丸めない）
        $history = $this->history([2], [300, 300, 302]);
        $screener = new Screener($this->condition([['period' => 2, 'min_rate' => '0', 'weight' => '3']]));
        $this->assertSame('0.99', $screener->screen($history)['score']);
    }

    public function test_浮動小数点では誤差が出る値でも正しく切り捨てる(): void
    {
        // 浮動小数点だと 0.29 × 100 が 28.999… になり、小数第 2 位で切り捨てると 0.28 になってしまう
        $this->assertSame(0.28, floor(0.29 * 100) / 100);

        $history = $this->history([2], [100, 100, 100.58]); // 上昇率 0.29%
        $screener = new Screener($this->condition([
            ['period' => 2, 'min_rate' => '0', 'weight' => '1'],
        ]));
        $this->assertSame('0.29', $screener->screen($history)['score']);
    }

    public function test_同点なら銘柄コードの昇順で順位を付ける(): void
    {
        $screener = new Screener($this->condition([['period' => 2, 'min_rate' => '0', 'weight' => '1']]));
        $ranking = $screener->rank([
            '30000' => $this->history([2], [100, 100, 104]), // 2%
            '10000' => $this->history([2], [100, 100, 104]), // 2%
            '20000' => $this->history([2], [100, 100, 108]), // 4%
            '40000' => $this->history([2], [100, 100, 96]),  // 不通過
        ]);

        $this->assertSame(['20000', '10000', '30000'], array_column($ranking, 'code'));
        $this->assertSame([1, 2, 3], array_column($ranking, 'rank'));
        $this->assertSame('4.00', $ranking[0]['score']);
    }

    public function test_上昇率の上限は含まない(): void
    {
        // MA2 の上昇率：100,100 → 101（MA2 50→… ）を作らず、終値 100, 102, 104 で MA2 は 101→103、上昇率 ≒ 1.98%
        $closes = [100, 102, 104];
        $rate = (float) $this->history([2], $closes)->rate(2);
        $pass = fn (string $max) => (new Screener($this->condition([['period' => 2, 'min_rate' => '0', 'max_rate' => $max, 'weight' => '1']])))
            ->screen($this->history([2], $closes)) !== null;

        $this->assertTrue($pass('2'));                              // 1.98 ＜ 2 → 通過
        $this->assertFalse($pass('1.9'));                           // 上限を超える
        $this->assertFalse($pass(Num::round((string) $rate, 10)));  // ちょうど上限は通さない（下限 ≦ 率 ＜ 上限）
        $this->assertNotNull((new Screener($this->condition([['period' => 2, 'min_rate' => '0', 'weight' => '1']])))->screen($this->history([2], $closes))); // 上限なし
    }

    public function test_値動きの大きさは下限以上上限未満で計算できなければ通さない(): void
    {
        $rows = array_map(fn ($c) => [$c, 1000], [100, 102, 100, 103, 101, 104]); // 前日比が ±2〜3% で揺れる
        $make = fn (array $volatility) => $this->condition([['period' => 2, 'min_rate' => '-100', 'weight' => '1']], extra: ['buy_volatility' => $volatility]);

        $condition = $make(['period' => 5, 'min' => null, 'max' => null]);
        $value = (float) $this->historyFor($condition, $rows)->volatility(5);
        $this->assertGreaterThan(2.0, $value);

        $result = (new Screener($make(['period' => 5, 'min' => '2', 'max' => '3'])))->screen($this->historyFor($make(['period' => 5, 'min' => '2', 'max' => '3']), $rows));
        $this->assertNotNull($result);
        $this->assertEqualsWithDelta($value, (float) $result['volatility'], 1e-8);
        $this->assertNull((new Screener($make(['period' => 5, 'min' => '3', 'max' => null])))->screen($this->historyFor($make(['period' => 5, 'min' => '3', 'max' => null]), $rows)));
        $this->assertNull((new Screener($make(['period' => 5, 'min' => null, 'max' => '2'])))->screen($this->historyFor($make(['period' => 5, 'min' => null, 'max' => '2']), $rows)));
        // 6 日分の終値では、前日比は 5 本。日数 6 は計算できないので通さない
        $this->assertNull((new Screener($make(['period' => 6, 'min' => '0', 'max' => null])))->screen($this->historyFor($make(['period' => 6, 'min' => '0', 'max' => null]), $rows)));
    }

    public function test_下限が空欄なら下限なしで上限だけで絞る(): void
    {
        // MA2 の上昇率：下げ続ける銘柄は −4% 台
        $falling = $this->history([2], [110, 105, 100]);
        $make = fn (?string $min, ?string $max) => new Screener($this->condition([['period' => 2, 'min_rate' => $min, 'max_rate' => $max, 'weight' => '1']]));

        $this->assertNotNull($make(null, '-1.0')->screen($falling));   // −1.0% 未満（下向きの帯）
        $this->assertNull($make(null, '-5.0')->screen($falling));      // −5.0% 未満ではない
        $this->assertNotNull($make(null, null)->screen($falling));     // 下限・上限なし：計算できれば通す
        $this->assertNull($make(null, null)->screen($this->history([2], [100, 101]))); // 計算できなければ通さない
    }

    /**
     * 並べ方（docs/02 §3.4）：銘柄ごとに [終値, 出来高, 売買代金] の履歴を積み、順位を見る
     *
     * @param  array<string, list<array{0: float|int, 1?: int|null, 2?: int|null}>>  $series
     */
    private function rankWith(array $extra, array $series, array $buyMas = [['period' => 2, 'min_rate' => null, 'weight' => '1']]): array
    {
        $condition = $this->condition($buyMas, extra: $extra);
        $histories = [];
        foreach ($series as $code => $rows) {
            $history = $condition->newHistory();
            foreach ($rows as $row) {
                $history->push((string) $row[0], isset($row[1]) ? (string) $row[1] : null, isset($row[2]) ? (string) $row[2] : null);
            }
            $histories[$code] = $history;
        }

        return (new Screener($condition))->rank($histories);
    }

    public function test_売買代金の高い順と低い順で並び値がない銘柄は外し同点はコード順(): void
    {
        $series = [
            '1000' => [[100], [100, 10, 5_000], [101, 10, 3_000_000]],
            '2000' => [[100], [100, 10, 5_000], [101, 10, 9_000_000]],
            '3000' => [[100], [100, 10, 5_000], [101, 10, null]],        // 売買代金がない日 → 外す
            '4000' => [[100], [100, 10, 5_000], [101, 10, 3_000_000]],   // 1000 と同点
        ];
        $codes = fn (array $ranked) => array_column($ranked, 'code');

        $desc = $this->rankWith(['score_source' => 'turnover'], $series);
        $this->assertSame(['2000', '1000', '4000'], $codes($desc));
        $this->assertSame('9000000', $desc[0]['score']); // 売買代金は円の整数で出す
        $this->assertSame(['1000', '4000', '2000'], $codes($this->rankWith(['score_source' => 'turnover', 'score_order' => 'asc'], $series)));
    }

    public function test_MA1本の上昇率は買い条件にないMAでも並べられ切り捨てない(): void
    {
        // 買い条件は MA2 だけ。並べ方は MA3。MA3 の上昇率が 0.001% だけ違う 2 銘柄も、切り捨てずに見分ける
        $series = [
            '1000' => [[100], [100], [100], [100.003]],
            '2000' => [[100], [100], [100], [100.006]],
            '3000' => [[100], [100], [100], [99]],
        ];
        $ranked = $this->rankWith(['score_source' => 'ma_single', 'score_period' => 3], $series);
        $this->assertSame(['2000', '1000', '3000'], array_column($ranked, 'code'));
        $this->assertSame(['3000', '1000', '2000'], array_column($this->rankWith(['score_source' => 'ma_single', 'score_period' => 3, 'score_order' => 'asc'], $series), 'code'));
    }

    public function test_前日比と値動きと出来高倍率でも並べられる(): void
    {
        $series = [
            '1000' => [[100, 10], [101, 10], [103, 30]],  // 前日比 +1.98%、出来高倍率 3 倍（前の 2 日の平均 10）
            '2000' => [[100, 10], [110, 10], [99, 15]],   // 前日比 −10%、値動きが大きい
            '3000' => [[100, 10], [100, 10], [100, 10]],  // 前日比 0、値動き 0
        ];
        $codes = fn (array $extra) => array_column($this->rankWith($extra, $series), 'code');

        $this->assertSame(['1000', '3000', '2000'], $codes(['score_source' => 'change_rate']));
        $this->assertSame(['2000', '3000', '1000'], $codes(['score_source' => 'change_rate', 'score_order' => 'asc']));
        $this->assertSame(['2000', '1000', '3000'], $codes(['score_source' => 'volatility', 'score_period' => 2]));
        $this->assertSame(['3000', '1000', '2000'], $codes(['score_source' => 'volatility', 'score_period' => 2, 'score_order' => 'asc']));
        // 出来高倍率の条件を使っていれば、その期間で計算する（ここでは 2 日）
        $this->assertSame(['1000', '2000', '3000'], $codes(['score_source' => 'volume_ratio', 'buy_volume' => ['period' => 2, 'min_ratio' => null]]));
        // 条件を使わなければ 20 日で計算するので、履歴が足りない銘柄はすべて外れる
        $this->assertSame([], $codes(['score_source' => 'volume_ratio']));
    }

    public function test_今までの合計は高い順で切り捨てたまま(): void
    {
        // MA1 の上昇率 ＝ 前日比
        $series = ['1000' => [[100], [101.2345]], '2000' => [[100], [102]]];
        $ma1 = [['period' => 1, 'min_rate' => null, 'weight' => '1']];
        $ranked = $this->rankWith([], $series, $ma1);
        $this->assertSame(['2000', '1000'], array_column($ranked, 'code'));
        $this->assertSame('1.23', $ranked[1]['score']); // 1.2345% → 1.23（切り捨て）
        $this->assertSame(['1000', '2000'], array_column($this->rankWith(['score_order' => 'asc'], $series, $ma1), 'code'));
    }
}

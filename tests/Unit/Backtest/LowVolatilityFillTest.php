<?php

namespace Tests\Unit\Backtest;

use App\Domain\Backtest\BacktestCondition;
use App\Domain\Backtest\BottomCut;
use App\Domain\Backtest\DayDecider;
use App\Domain\Backtest\PriceHistory;
use PHPUnit\Framework\TestCase;

/**
 * 第5弾のルール G（2026-11-27、docs/02・03）：値動きの大きさ 60 日の上から外す、余ったお金で株数を足す
 */
class LowVolatilityFillTest extends TestCase
{
    public function test_値動き60日は市場の営業日で数え_値がない日の前後は数えず_データの数で割る(): void
    {
        $h = new PriceHistory([], dayWindow: 61);
        $closes = [];
        foreach (range(0, 70) as $day) {
            if ($day === 40) {
                continue; // この銘柄だけデータがない日
            }
            $closes[$day] = 100 + ($day % 7) * 3 + ($day % 3);
            $h->push((string) $closes[$day], null, null, $day);
        }
        // 11〜70 日目の騰落（40 日目と 41 日目は、当日か前の日に値がないので数えない）→ 58 個
        $changes = [];
        foreach (range(11, 70) as $d) {
            if (isset($closes[$d], $closes[$d - 1])) {
                $changes[] = $closes[$d] / $closes[$d - 1] - 1;
            }
        }
        $this->assertCount(58, $changes);
        $mean = array_sum($changes) / count($changes);
        $expected = sqrt(array_sum(array_map(fn ($x) => ($x - $mean) ** 2, $changes)) / count($changes));
        $this->assertEqualsWithDelta($expected, $h->volatility60(70), 1e-15);

        // 騰落が 45 個に満たなければ値なし（0〜44 日目までだと 44 個）
        $short = new PriceHistory([], dayWindow: 61);
        foreach (range(0, 44) as $day) {
            $short->push((string) (100 + $day % 5), null, null, $day);
        }
        $this->assertNull($short->volatility60(44));
        $short->push('101', null, null, 45);
        $this->assertNotNull($short->volatility60(45));
    }

    public function test_上から外す物差しは高い方から数え_同じ値は銘柄コードの大きい方から外す(): void
    {
        $out = BottomCut::excluded([
            'vol60' => ['10' => 5.0, '20' => 5.0, '30' => 1.0, '40' => null, '50' => 2.0],
            'ret1m' => ['10' => 9.0, '20' => 9.0, '30' => 9.0, '40' => 0.5, '50' => 9.0],
        ], '30', ['vol60']);
        // vol60：値がある 4 銘柄の 30% ＝ 1 銘柄（いちばん高い 5.0 が 2 つ → 銘柄コードの大きい 20）。ret1m は今までどおり下から（40）
        $this->assertSame(['20' => ['vol60'], '40' => ['ret1m']], $out);
        $this->assertSame([], BottomCut::excluded(['vol60' => ['10' => 1.0, '20' => 2.0]], '30', ['vol60'])); // 2 × 0.3 → 0 銘柄
    }

    public function test_余ったお金で株数を足すときは売る前の全部の持ち株の買値を引き_判断日の終値で順位の順に100株ずつ足す(): void
    {
        $condition = BacktestCondition::fromSnapshot([
            'capital' => 1_000_000, 'target_holdings' => 2, 'buy_timing' => 'open', 'sell_timing' => 'open',
            'buy_mas' => [], 'buy_relations' => [], 'price_max' => 10_000, 'price_min' => null,
            'score_source' => 'turnover', 'score_period' => null, 'score_order' => 'desc',
            'sell_rank_enabled' => true, 'sell_rank_n' => 2, 'fill_cash' => true,
        ]);
        $this->assertTrue($condition->fillCash);
        // 売買代金：B ＞ C ＞ A。持っている A は 3 位で売り、B・C を買う
        $closes = ['A' => '1100', 'B' => '900', 'C' => '1500'];
        $turnovers = ['A' => '1000', 'B' => '3000', 'C' => '2000'];
        $histories = [];
        $quotes = [];
        foreach ($closes as $code => $close) {
            $histories[$code] = $condition->newHistory();
            $histories[$code]->push($close, null, $turnovers[$code], 0);
            $quotes[$code] = ['close' => $close];
        }
        $lots = [7 => ['code' => 'A', 'quantity' => 300, 'peak' => '1100', 'day' => 0, 'price' => '1000']];

        $orders = (new DayDecider($condition))->decide('2025-01-31', 0, $histories, $quotes, $lots, false, '50000')['orders'];

        // 1 銘柄の予算 50 万：B は 500 株（45 万）、C は 300 株（45 万）。
        // 残り ＝ 100 万 ＋ 確定損益 5 万 − 売る前の持ち株の買値 30 万 ＋ 売る A の代金 33 万 − 45 万 − 45 万 ＝ 18 万。
        // B（100 株 9 万）に 2 回足せる。C（100 株 15 万）は 1 回目の B の後に残り 9 万なので足せない
        $this->assertSame([['sell', 'A', 300], ['buy', 'B', 700], ['buy', 'C', 300]], array_map(fn ($o) => [$o['side'], $o['code'], $o['quantity']], $orders));
        $this->assertSame(200, $orders[1]['reason']['filled']);
        $this->assertArrayNotHasKey('filled', $orders[2]['reason']);

        // お金が減ったときは、1 銘柄の予算を「残り ÷ 空いた枠の数」までにする（確定損益 −40 万）。
        // 残り ＝ 100 万 − 40 万 − 30 万 ＋ 33 万 ＝ 63 万、空いた枠 2 → 予算 31.5 万：B は 300 株（27 万）、C は 200 株（30 万）。
        // 残り 6 万では B（9 万）も C（15 万）も足せない
        $orders = (new DayDecider($condition))->decide('2025-01-31', 0, $histories, $quotes, $lots, false, '-400000')['orders'];
        $this->assertSame([300, 300, 200], array_column($orders, 'quantity'));

        // 足さない条件なら今までどおり（お金が減っても予算は運用額 ÷ 保有数）
        $plain = BacktestCondition::fromSnapshot(['fill_cash' => false] + [
            'capital' => 1_000_000, 'target_holdings' => 2, 'buy_timing' => 'open', 'sell_timing' => 'open',
            'buy_mas' => [], 'buy_relations' => [], 'price_max' => 10_000, 'price_min' => null,
            'score_source' => 'turnover', 'score_period' => null, 'score_order' => 'desc', 'sell_rank_enabled' => true, 'sell_rank_n' => 2,
        ]);
        $orders = (new DayDecider($plain))->decide('2025-01-31', 0, $histories, $quotes, $lots, false, '50000')['orders'];
        $this->assertSame([300, 500, 300], array_column($orders, 'quantity'));
        $orders = (new DayDecider($plain))->decide('2025-01-31', 0, $histories, $quotes, $lots, false, '-400000')['orders'];
        $this->assertSame([300, 500, 300], array_column($orders, 'quantity'));
    }

    public function test_値動き60日で外す条件はさかのぼる日数が60日になる(): void
    {
        $condition = BacktestCondition::fromSnapshot([
            'capital' => 3_000_000, 'target_holdings' => 10, 'buy_timing' => 'open', 'sell_timing' => 'open',
            'buy_mas' => [], 'buy_relations' => [], 'price_max' => 3000, 'price_min' => 200,
            'score_source' => 'turnover', 'score_period' => 20, 'score_order' => 'desc', 'sell_rank_enabled' => true, 'sell_rank_n' => 10,
            'decision_frequency' => 'month_end', 'cut_factors' => ['vol60'], 'cut_pct' => '30', 'price_filter' => 'before_raw',
        ]);
        $this->assertSame(60, $condition->lookbackDays()); // 判断日を含めて 61 日（60 個の騰落）
        $this->assertFalse($condition->fillCash);          // 前のスナップショット（項目なし）は足さない
    }

    public function test_上限を超えても持つ条件では持ち株だけ上限を超えても並べ_新しく買うのは範囲内だけ(): void
    {
        $snapshot = [
            'capital' => 1_000_000, 'target_holdings' => 2, 'buy_timing' => 'open', 'sell_timing' => 'open',
            'buy_mas' => [], 'buy_relations' => [], 'price_max' => 1000, 'price_min' => 200,
            'score_source' => 'turnover', 'score_period' => null, 'score_order' => 'desc', 'sell_rank_enabled' => true, 'sell_rank_n' => 2,
            'price_filter' => 'before_raw',
        ];
        // 売買代金：D ＞ A ＞ B ＞ C ＞ E。A（持ち株）と D は調整前で 1,000 円超え。E（持ち株）は 200 円未満
        $raw = ['A' => '1500', 'B' => '900', 'C' => '800', 'D' => '1200', 'E' => '150'];
        $turnovers = ['A' => '4000', 'B' => '3000', 'C' => '2000', 'D' => '5000', 'E' => '1000'];
        $histories = [];
        $quotes = [];
        foreach ($raw as $code => $close) {
            $histories[$code] = BacktestCondition::fromSnapshot($snapshot)->newHistory();
            $histories[$code]->push($close, null, $turnovers[$code], 0);
            $quotes[$code] = ['close' => $close, 'raw_close' => $close];
        }
        $lots = [1 => ['code' => 'A', 'quantity' => 100, 'peak' => '1500', 'day' => 0, 'price' => '900'],
            2 => ['code' => 'E', 'quantity' => 100, 'peak' => '300', 'day' => 0, 'price' => '300']];
        $orders = fn (array $extra) => array_map(fn ($o) => [$o['side'], $o['code']],
            (new DayDecider(BacktestCondition::fromSnapshot($extra + $snapshot)))->decide('2025-01-31', 0, $histories, $quotes, $lots)['orders']);

        // 上限を超えても持つ：A は並びに残って 1 位なので持ち続ける。D は持っていないので外れる。E は下限未満で外れて売る。空いた 1 枠は B
        $this->assertSame([['sell', 'E'], ['buy', 'B']], $orders(['hold_over_max' => true]));
        // 今までどおり：A も上限を超えて並びから外れ、売る。B・C を買う
        $this->assertSame([['sell', 'A'], ['sell', 'E'], ['buy', 'B'], ['buy', 'C']], $orders([]));
    }
}

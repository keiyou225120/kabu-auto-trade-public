<?php

namespace Tests\Unit\Backtest;

use App\Domain\Backtest\BacktestCondition;
use App\Domain\Backtest\PriceHistory;
use App\Domain\Backtest\SellJudge;
use PHPUnit\Framework\TestCase;

class SellJudgeTest extends TestCase
{
    private function judge(array $sell): SellJudge
    {
        return new SellJudge(BacktestCondition::fromSnapshot($sell + [
            'capital' => 1_000_000, 'target_holdings' => 5, 'buy_timing' => 'open', 'sell_timing' => 'open',
            'buy_mas' => [['period' => 2, 'min_rate' => '0', 'weight' => '1']], 'buy_relations' => [],
            'price_max' => 2000, 'price_min' => null,
        ]));
    }

    /** 下落中の履歴：MA2 の変化率 −5%、MA2 = 95 ＜ MA3 = 96.66… */
    private function falling(): PriceHistory
    {
        $history = new PriceHistory([2, 3, 10]);
        foreach (['100', '100', '100', '90'] as $close) {
            $history->push($close);
        }

        return $history;
    }

    public function test_aはn位ちょうどなら保持しn足す1位と圏外なら売る(): void
    {
        $judge = $this->judge(['sell_rank_enabled' => true, 'sell_rank_n' => 3]);

        $this->assertNull($judge->judge($this->falling(), 3));
        $this->assertSame([['group' => 'A', 'rank' => 4, 'keep' => 3]], $judge->judge($this->falling(), 4));
        $this->assertSame([['group' => 'A', 'rank' => null, 'keep' => 3]], $judge->judge($this->falling(), null));
    }

    public function test_bはグループ内のすべてが売り基準以下のときだけ成立する(): void
    {
        $both = $this->judge(['sell_ma_change_enabled' => true, 'sell_ma_changes' => [
            ['period' => 2, 'threshold' => '-5'],   // −5% ≤ −5% → 成立（ちょうど等しい）
            ['period' => 3, 'threshold' => '-3'],   // MA3：100 → 96.67 で −3.33% ≤ −3% → 成立
        ]]);
        $this->assertSame('B', $both->judge($this->falling(), 1)[0]['group']);

        $oneFails = $this->judge(['sell_ma_change_enabled' => true, 'sell_ma_changes' => [
            ['period' => 2, 'threshold' => '-5'],
            ['period' => 3, 'threshold' => '-4'],   // −3.33% ≤ −4% は不成立
        ]]);
        $this->assertNull($oneFails->judge($this->falling(), 1));
    }

    public function test_maを計算できない条件は不成立(): void
    {
        $judge = $this->judge([
            'sell_ma_change_enabled' => true, 'sell_ma_changes' => [['period' => 10, 'threshold' => '100']],
            'sell_cross_enabled' => true, 'sell_crosses' => [['a' => 2, 'b' => 10]],
        ]);
        $this->assertNull($judge->judge($this->falling(), 1));
    }

    public function test_cはma_aがma_bより小さいとき成立する(): void
    {
        $this->assertSame('C', $this->judge(['sell_cross_enabled' => true, 'sell_crosses' => [['a' => 2, 'b' => 3]]])->judge($this->falling(), 1)[0]['group']);
        $this->assertNull($this->judge(['sell_cross_enabled' => true, 'sell_crosses' => [['a' => 3, 'b' => 2]]])->judge($this->falling(), 1));
    }

    public function test_グループ間はorでoffのグループは無視する(): void
    {
        // A は保持（1 位）、C は成立 → 売る
        $judge = $this->judge([
            'sell_rank_enabled' => true, 'sell_rank_n' => 3,
            'sell_cross_enabled' => true, 'sell_crosses' => [['a' => 2, 'b' => 3]],
        ]);
        $this->assertSame(['C'], array_column($judge->judge($this->falling(), 1), 'group'));

        // B は OFF（値が入っていても判定しない）
        $off = $this->judge([
            'sell_rank_enabled' => true, 'sell_rank_n' => 3,
            'sell_ma_change_enabled' => false, 'sell_ma_changes' => [['period' => 2, 'threshold' => '100']],
        ]);
        $this->assertNull($off->judge($this->falling(), 1));
    }

    public function test_dは終値が最高値から下げ幅以上下がったら成立する(): void
    {
        $judge = $this->judge(['sell_trailing_enabled' => true, 'sell_trailing_pct' => '10']);
        // 終値 90。最高値 100 なら線 90（ちょうど等しい → 成立）、最高値 99 なら線 89.1（不成立）
        $this->assertSame(
            [['group' => 'D', 'close' => '90', 'peak' => '100', 'line' => '90.0000', 'pct' => '10']],
            $judge->judge($this->falling(), 1, '100', 3),
        );
        $this->assertNull($judge->judge($this->falling(), 1, '99', 3));
    }

    public function test_eは買った日を0日目としてn日目以降に成立する(): void
    {
        $judge = $this->judge(['sell_time_enabled' => true, 'sell_time_days' => 5]);

        $this->assertNull($judge->judge($this->falling(), 1, '100', 4));
        $this->assertSame([['group' => 'E', 'days' => 5, 'limit' => 5]], $judge->judge($this->falling(), 1, '100', 5));
    }

    public function test_古いスナップショットではdとeは使わない(): void
    {
        $this->assertNull($this->judge(['sell_rank_enabled' => true, 'sell_rank_n' => 10])->judge($this->falling(), 1, '1000', 999));
    }
}

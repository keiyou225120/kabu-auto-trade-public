<?php

namespace Tests\Unit\Backtest;

use App\Domain\Backtest\BacktestCondition;
use PHPUnit\Framework\TestCase;

class BacktestConditionTest extends TestCase
{
    private function snapshot(array $overrides = []): array
    {
        return array_replace([
            'capital' => 1_000_000, 'target_holdings' => 5, 'buy_timing' => 'open', 'sell_timing' => 'open',
            'buy_mas' => [['period' => 5, 'min_rate' => '0', 'weight' => '1'], ['period' => 75, 'min_rate' => '0', 'weight' => '1']],
            'buy_relations' => [], 'price_max' => 2000, 'price_min' => null,
            'sell_rank_enabled' => true, 'sell_rank_n' => 10,
        ], $overrides);
    }

    public function test_抜け条件のない古いスナップショットは条件なしとして読む(): void
    {
        $condition = BacktestCondition::fromSnapshot($this->snapshot());

        $this->assertSame([], $condition->buyCrosses);
        $this->assertSame(76, $condition->lookbackDays()); // 今までどおり 最大の MA 期間 ＋ 1
    }

    public function test_株価はpriceのままmaは期間の数字にそろえる(): void
    {
        $condition = BacktestCondition::fromSnapshot($this->snapshot([
            'buy_relations' => [['a' => 'price', 'b' => '75']],
            'buy_crosses' => [['x' => '5', 'y' => 'price', 'days' => '3']],
        ]));

        $this->assertSame([['a' => 'price', 'b' => 75]], $condition->buyRelations);
        $this->assertSame([['x' => 5, 'y' => 'price', 'days' => 3]], $condition->buyCrosses);
    }

    public function test_遡り日数は最大のma期間に最大の日数を足す(): void
    {
        $condition = BacktestCondition::fromSnapshot($this->snapshot([
            'buy_crosses' => [['x' => 5, 'y' => 75, 'days' => 3], ['x' => 'price', 'y' => 5, 'days' => 10]],
        ]));

        $this->assertSame(85, $condition->lookbackDays());
        $this->assertSame(75, $condition->maxPeriod());
    }

    public function test_高値更新と出来高倍率の遡り日数(): void
    {
        // MA75 ＋ 1 ＝ 76、高値更新 100 ＋ 5 ＝ 105、出来高 20 → 105
        $condition = BacktestCondition::fromSnapshot($this->snapshot([
            'buy_breakout' => ['period' => 100, 'days' => 5], 'buy_volume' => ['period' => 20, 'min_ratio' => '2'], 'score_source' => 'volume_ratio',
        ]));

        $this->assertSame(105, $condition->lookbackDays());
        $this->assertSame(['period' => 20, 'min_ratio' => '2'], $condition->buyVolume);
        $this->assertSame('volume_ratio', $condition->scoreSource);
    }

    public function test_古いスナップショットは高値更新と出来高を使わず点数はma上昇率(): void
    {
        $condition = BacktestCondition::fromSnapshot($this->snapshot());

        $this->assertSame([null, null, 'ma_rate'], [$condition->buyBreakout, $condition->buyVolume, $condition->scoreSource]);
    }
}

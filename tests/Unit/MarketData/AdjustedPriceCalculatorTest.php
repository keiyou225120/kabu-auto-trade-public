<?php

namespace Tests\Unit\MarketData;

use App\Domain\MarketData\AdjustedPriceCalculator;
use PHPUnit\Framework\TestCase;

class AdjustedPriceCalculatorTest extends TestCase
{
    private function row(string $date, float|string|null $close, float|string $factor = 1, int|string|null $volume = 1000): array
    {
        return ['date' => $date, 'open' => $close, 'high' => $close, 'low' => $close, 'close' => $close, 'volume' => $volume, 'adj_factor' => $factor];
    }

    public function test_分割が無ければ調整後価格は調整前と同じ(): void
    {
        $results = (new AdjustedPriceCalculator)->calculate([
            $this->row('2025-01-06', 1000),
            $this->row('2025-01-07', 1010.5),
        ]);

        $this->assertSame('1.000000000000', $results[0]['cumulative_adj_factor']);
        $this->assertSame('1.000000000000', $results[1]['cumulative_adj_factor']);
        $this->assertSame('1000.000000', $results[0]['adj_close']);
        $this->assertSame('1010.500000', $results[1]['adj_close']);
        $this->assertSame('1000.000000', $results[1]['adj_volume']);
    }

    public function test_1対2分割では分割日より前の価格が半分出来高が2倍になる(): void
    {
        $results = (new AdjustedPriceCalculator)->calculate([
            $this->row('2025-06-06', 2000, 1, 500),
            $this->row('2025-06-09', 2020, 1, 500),
            $this->row('2025-06-10', 1015, 0.5, 1000), // 分割日
            $this->row('2025-06-11', 1030, 1, 1000),
        ]);

        $this->assertSame('1000.000000', $results[0]['adj_close']);
        $this->assertSame('1010.000000', $results[1]['adj_close']);
        $this->assertSame('1000.000000', $results[1]['adj_volume']);
        // 分割日当日は掛けない（既定）
        $this->assertSame('1015.000000', $results[2]['adj_close']);
        $this->assertSame('1030.000000', $results[3]['adj_close']);
    }

    public function test_分割が複数回あれば係数を掛け合わせる(): void
    {
        $results = (new AdjustedPriceCalculator)->calculate([
            $this->row('2024-01-04', 4000),
            $this->row('2024-06-03', 2000, 0.5), // 1:2
            $this->row('2025-01-06', 3000),
            $this->row('2025-04-01', 1000, 0.333333), // 1:3（J-Quants は小数で返す）
            $this->row('2025-04-02', 1000),
        ]);

        // 2024-01-04 は 0.5 × 0.333333 = 0.1666665
        $this->assertSame('0.166666500000', $results[0]['cumulative_adj_factor']);
        $this->assertSame('666.666000', $results[0]['adj_close']);
        $this->assertSame('0.333333000000', $results[1]['cumulative_adj_factor']);
        $this->assertSame('999.999000', $results[2]['adj_close']);
        $this->assertSame('1000.000000', $results[4]['adj_close']);
    }

    public function test_併合では過去の価格が大きくなる(): void
    {
        $results = (new AdjustedPriceCalculator)->calculate([
            $this->row('2025-03-31', 100, 1, 10000),
            $this->row('2025-04-01', 1000, 10, 1000), // 10:1 併合
        ]);

        $this->assertSame('1000.000000', $results[0]['adj_close']);
        $this->assertSame('1000.000000', $results[0]['adj_volume']);
    }

    public function test_入力の並び順に関係なく日付で計算し入力順で返す(): void
    {
        $results = (new AdjustedPriceCalculator)->calculate([
            'b' => $this->row('2025-06-10', 1000, 0.5),
            'a' => $this->row('2025-06-09', 2000),
        ]);

        $this->assertSame(['b', 'a'], array_keys($results));
        $this->assertSame('1000.000000', $results['a']['adj_close']);
    }

    public function test_価格がnullの日はnullのまま(): void
    {
        $results = (new AdjustedPriceCalculator)->calculate([
            $this->row('2025-06-09', null, 1, null),
            $this->row('2025-06-10', 1000, 0.5),
        ]);

        $this->assertNull($results[0]['adj_close']);
        $this->assertNull($results[0]['adj_volume']);
        $this->assertSame('0.500000000000', $results[0]['cumulative_adj_factor']);
    }

    public function test_当日にも掛ける設定では分割日自身も調整される(): void
    {
        $results = (new AdjustedPriceCalculator(includeSameDay: true))->calculate([
            $this->row('2025-06-09', 2000),
            $this->row('2025-06-10', 2000, 0.5),
        ]);

        $this->assertSame('1000.000000', $results[1]['adj_close']);
        $this->assertSame('1000.000000', $results[0]['adj_close']);
    }

    public function test_1日分の累積係数をイベントから求めると全期間計算と一致する(): void
    {
        $calc = new AdjustedPriceCalculator;
        $events = ['2024-06-03' => '0.5', '2025-04-01' => '0.333333'];

        $this->assertSame('0.166666500000', $calc->cumulativeFactorFor('2024-01-04', $events));
        $this->assertSame('0.333333000000', $calc->cumulativeFactorFor('2024-06-03', $events));
        $this->assertSame('1.000000000000', $calc->cumulativeFactorFor('2025-04-01', $events));
    }

    public function test_調整後価格は小数第6位で四捨五入する(): void
    {
        $result = (new AdjustedPriceCalculator)->apply(['date' => '2025-01-01', 'close' => '1000', 'volume' => '1'], '0.3333333333335');

        $this->assertSame('333.333333', $result['adj_close']);
        $this->assertSame('3.000000', $result['adj_volume']);
    }
}

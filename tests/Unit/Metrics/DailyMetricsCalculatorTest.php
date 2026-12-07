<?php

namespace Tests\Unit\Metrics;

use App\Domain\Backtest\PriceHistory;
use App\Domain\Metrics\DailyMetricsCalculator;
use PHPUnit\Framework\TestCase;

class DailyMetricsCalculatorTest extends TestCase
{
    /** 終値の並びから日足を作る（始値＝前日の終値、高値・安値は終値 ±1） */
    private function rows(array $closes, ?array $opens = null): array
    {
        return array_map(fn ($c, $i) => [
            'date' => sprintf('2025-01-%02d', $i + 1),
            'open' => $opens[$i] ?? ($i > 0 ? $closes[$i - 1] : $c),
            'high' => $c + 1, 'low' => $c - 1, 'close' => $c, 'volume' => 1000 + 10 * $i,
        ], $closes, array_keys($closes));
    }

    public function test_MAと上昇率はアプリのPriceHistoryと一致する(): void
    {
        $closes = [];
        for ($i = 0; $i < 130; $i++) {
            $closes[] = round(1000 + 50 * sin($i / 7) + 3 * $i, 1);
        }
        $result = (new DailyMetricsCalculator)->calculate($this->rows($closes));
        $history = new PriceHistory(DailyMetricsCalculator::MA_PERIODS);
        foreach ($closes as $i => $close) {
            $history->push((string) $close);
            foreach ([5, 25, 75, 100] as $p) {
                $this->assertEqualsWithDelta($history->ma($p) === null ? null : (float) $history->ma($p), $result[$i]["ma{$p}"], 1e-6, "ma{$p} {$i}");
                $this->assertEqualsWithDelta($history->rate($p) === null ? null : (float) $history->rate($p), $result[$i]["ma{$p}_rate"], 1e-6, "ma{$p}_rate {$i}");
            }
        }
        $this->assertNull($result[98]['ma100']);
        $this->assertNotNull($result[99]['ma100']);
        $this->assertNull($result[99]['ma100_rate']); // 前日の MA100 がまだない
        $this->assertEqualsWithDelta(($closes[1] / $closes[0] - 1) * 100, $result[1]['change_rate'], 1e-9);
    }

    public function test_出来高倍率と値動きの大きさ(): void
    {
        $closes = array_map(fn ($i) => 100 + ($i % 2 === 0 ? 0 : 1), range(0, 70));
        $result = (new DailyMetricsCalculator)->calculate($this->rows($closes));

        // 出来高は 1000 + 10i。20 日目：当日 1200 ÷ 前 20 日（1000〜1190）の平均 1095
        $this->assertNull($result[19]['volume_ratio']);
        $this->assertEqualsWithDelta(1200 / 1095, $result[20]['volume_ratio'], 1e-9);
        // 前日比は +1% と −0.990…% を交互に繰り返す。20 日・60 日の標本標準偏差
        $this->assertNull($result[19]['volatility20']);
        $changes = array_map(fn ($i) => ($closes[$i] / $closes[$i - 1] - 1) * 100, range(1, 20));
        $mean = array_sum($changes) / 20;
        $expected = sqrt(array_sum(array_map(fn ($c) => ($c - $mean) ** 2, $changes)) / 19);
        $this->assertEqualsWithDelta($expected, $result[20]['volatility20'], 1e-9);
        $this->assertNull($result[59]['volatility60']);
        $this->assertNotNull($result[60]['volatility60']);
    }

    public function test_N日後の騰落率と20日以内の最大上昇率と最大下落率(): void
    {
        $closes = range(100, 190);                       // 毎日 1 円ずつ上がる
        $result = (new DailyMetricsCalculator)->calculate($this->rows($closes));

        // 0 日目に判断 → 1 日目の始値（＝前日の終値 100）で買う
        $this->assertEqualsWithDelta(1.0, $result[0]['result_ret1'], 1e-9);    // 1 日目の終値 101
        $this->assertEqualsWithDelta(6.0, $result[0]['result_ret5'], 1e-9);    // 6 日目の終値 106
        $this->assertEqualsWithDelta(61.0, $result[0]['result_ret60'], 1e-9);
        $this->assertEqualsWithDelta(22.0, $result[0]['result_max20'], 1e-9);  // 21 日目の高値 122
        $this->assertEqualsWithDelta(0.0, $result[0]['result_min20'], 1e-9);   // 1 日目の安値 100
        $this->assertNull($result[30]['result_ret60']);                         // 60 日後のデータがない
        $this->assertNull($result[90]['result_ret1']);                          // 最終日は翌日に買えない
    }

    public function test_トレーリングは最高値から下げた終値で判断し翌日の始値で売り売れなければ未決済(): void
    {
        // 買値 100（1 日目の始値）→ 110 まで上げて 104 に下がる（110 の −5% ＝ 104.5 以下）→ 翌日の始値 103 で売る
        $closes = [100, 105, 110, 104, 103, 120, 125];
        $opens = [100, 100, 106, 109, 103, 104, 121];
        $result = (new DailyMetricsCalculator)->calculate($this->rows($closes, $opens));

        $this->assertEqualsWithDelta(3.0, $result[0]['result_tr5_rate'], 1e-9);
        $this->assertSame([3, 0], [$result[0]['result_tr5_days'], $result[0]['result_tr5_open']]);
        // 10% では最後まで売れない → 最後の終値 125 で評価して未決済
        $this->assertEqualsWithDelta(25.0, $result[0]['result_tr10_rate'], 1e-9);
        $this->assertSame([5, 1], [$result[0]['result_tr10_days'], $result[0]['result_tr10_open']]);
        // 買った直後に下げたら、買値が基準（損切りと同じ）：3 日目判断 → 4 日目の始値 103 で買い、終値 103 は 103 の −3% 以内なので売らない
        $this->assertSame(1, $result[3]['result_tr3_open']);
    }

    public function test_日を指定するとその日より後の行だけを出し値は全部を計算したときと同じ(): void
    {
        // 160 日分（日付は 2025-01-01 から 1 日ずつ）。MA100 の上昇率まで出る長さにする
        $closes = array_map(fn ($i) => 100 + sin($i / 3) * 10 + $i * 0.1, range(0, 159));
        $rows = array_map(fn ($r, $i) => ['date' => date('Y-m-d', strtotime("2025-01-01 +{$i} days"))] + $r, $this->rows($closes), array_keys($closes));
        $all = (new DailyMetricsCalculator)->calculate($rows);
        $this->assertNotNull($all[120]['ma100_rate']);
        $this->assertSame(array_slice($all, 120), (new DailyMetricsCalculator)->calculate($rows, $all[120]['date']));
    }
}

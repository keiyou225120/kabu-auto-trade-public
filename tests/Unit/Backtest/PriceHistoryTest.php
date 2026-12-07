<?php

namespace Tests\Unit\Backtest;

use App\Domain\Backtest\Num;
use App\Domain\Backtest\PriceHistory;
use PHPUnit\Framework\TestCase;

class PriceHistoryTest extends TestCase
{
    private function history(array $periods, array $closes): PriceHistory
    {
        $history = new PriceHistory($periods);
        foreach ($closes as $close) {
            $history->push((string) $close);
        }

        return $history;
    }

    public function test_期間ちょうどの本数でmaが出て上昇率はn足す1本から出る(): void
    {
        $history = $this->history([3], [100, 110, 120]);
        $this->assertSame(0, bccomp('110', $history->ma(3), 10));
        $this->assertNull($history->rate(3)); // 前日の MA がまだ出せない

        $history->push('130');
        // MA(当日) = 120、MA(前日) = 110 → 上昇率 = 10 / 110 × 100
        $this->assertSame(0, bccomp('120', $history->ma(3), 10));
        $this->assertSame('9.09', Num::truncate($history->rate(3), 2));
    }

    public function test_ma1は終値そのもので上昇率は前日比(): void
    {
        $history = $this->history([1], [200]);
        $this->assertSame(0, bccomp('200', $history->ma(1), 10));
        $this->assertNull($history->rate(1)); // 前日の終値がまだない

        $history->push('210');
        $this->assertSame(0, bccomp('210', $history->ma(1), 10));
        $this->assertSame('5.00', Num::truncate($history->rate(1), 2));

        $history->push('189');
        $this->assertSame('-10.00', Num::truncate($history->rate(1), 2));
    }

    public function test_履歴不足ならnull(): void
    {
        $history = $this->history([5], [100, 101, 102, 103]);
        $this->assertNull($history->ma(5));
        $this->assertNull($history->rate(5));
    }

    public function test_移動合計で更新しても毎回足し直した値と一致する(): void
    {
        $closes = [];
        for ($i = 0; $i < 60; $i++) {
            $closes[] = (string) (1000 + ($i * 37 % 23) - ($i % 7) * 1.25);
        }
        $periods = [2, 5, 25];
        $history = new PriceHistory($periods);

        foreach ($closes as $i => $close) {
            $history->push($close);
            foreach ($periods as $n) {
                if ($i + 1 < $n) {
                    continue;
                }
                $window = array_slice($closes, $i + 1 - $n, $n);
                $expected = bcdiv(array_reduce($window, fn ($s, $c) => bcadd($s, $c, 10), '0'), (string) $n, 10);
                $this->assertSame(0, bccomp($expected, $history->ma($n), 10), "day {$i} MA{$n}");
            }
        }
    }

    public function test_下落なら上昇率はマイナス(): void
    {
        $history = $this->history([2], [100, 100, 90]);
        // MA(当日) = 95、MA(前日) = 100 → −5%
        $this->assertSame(0, bccomp('-5', $history->rate(2), 10));
    }

    /** 抜け条件 1 件の履歴を作り、1 日ずつ「抜けてから何日目か」を記録する */
    private function crossAges(int|string $x, int|string $y, array $closes): array
    {
        $history = new PriceHistory([2], [['x' => $x, 'y' => $y, 'days' => 3]]);
        $ages = [];
        foreach ($closes as $close) {
            $history->push((string) $close);
            $ages[] = $history->crossAge(0);
        }

        return $ages;
    }

    public function test_株価とmaの値を返す(): void
    {
        $history = $this->history([2], [100, 110]);
        $this->assertSame('110', $history->value('price'));
        $this->assertSame(0, bccomp('105', $history->value(2), 10));
        $this->assertNull((new PriceHistory([2]))->value('price'));
    }

    public function test_抜けた日を1日目として数え下に戻ったら外れる(): void
    {
        // 株価と MA2：d2 100=100（≦）→ d3 104>102（抜けた）→ d4 105>104.5 → d5 106>105.5 → d6 100<103（戻った）→ d7 103>101.5（また抜けた）
        $this->assertSame(
            [null, null, 1, 2, 3, null, 1],
            $this->crossAges('price', 2, [100, 100, 104, 105, 106, 100, 103]),
        );
    }

    public function test_等しい日は上に抜けていない扱い(): void
    {
        // d3 は 100 = MA2 100（＞ではない）。d4 で初めて抜ける
        $this->assertSame([null, null, null, 1], $this->crossAges('price', 2, [100, 100, 100, 104]));
    }

    public function test_前日の値が計算できない日は抜けた日に数えない(): void
    {
        // d1 は MA2 がまだ出せない。d2 で初めて比べられ、すでに上にあるので「抜けた日」は見ていない
        $this->assertSame([null, null, null], $this->crossAges('price', 2, [100, 110, 120]));
    }

    public function test_ma同士の抜けも数える(): void
    {
        $history = new PriceHistory([2, 3], [['x' => 2, 'y' => 3, 'days' => 3]]);
        $ages = [];
        foreach ([100, 100, 100, 100, 106] as $close) {
            $history->push((string) $close);
            $ages[] = $history->crossAge(0);
        }
        // d4 まで MA2 = MA3 = 100、d5 で MA2 103 ＞ MA3 102
        $this->assertSame([null, null, null, null, 1], $ages);
    }

    /** 高値更新（期間 N）の履歴を作り、1 日ずつ「初めて更新してから何日目か」を記録する */
    private function breakoutAges(int $n, array $closes): array
    {
        $history = new PriceHistory([2], [], $n);
        $ages = [];
        foreach ($closes as $close) {
            $history->push((string) $close);
            $ages[] = $history->breakoutAge();
        }

        return $ages;
    }

    public function test_高値を初めて更新した日を1日目として数え下がっても外れない(): void
    {
        // N=3。d4 は前 3 本（100,102,101）の最高値 102 を超えない（判定できる最初の日、更新なし）
        // d5 105 ＞ 102 → 初めて更新（1）、d6 106 も更新だが初めてではない（2）、d7 90 に下がっても数え続ける（3）
        $this->assertSame([null, null, null, null, 1, 2, 3], $this->breakoutAges(3, [100, 102, 101, 99, 105, 106, 90]));
    }

    public function test_一休みの日を挟んだ次の更新はまた初めて(): void
    {
        // d4 は更新なし、d5 で初めて更新（1）、d6 は更新なし（2）、d7 で再び更新 → また「初めて」（1）
        $this->assertSame([null, null, null, null, 1, 2, 1], $this->breakoutAges(3, [100, 100, 100, 100, 101, 100, 102]));
    }

    public function test_前日を判定できない日は初めての更新に数えない(): void
    {
        // N=3。d4 が判定できる最初の日で、すでに更新している → 前日を判定できないので「初めて」とは言えない
        $this->assertSame([null, null, null, null, null], $this->breakoutAges(3, [100, 101, 102, 103, 104]));
    }

    public function test_高値の比較は直近n本だけを見る(): void
    {
        // N=2。d1 の 200 は d4 の時点で窓（d2・d3）から外れているので、d4 の 110 は更新になる
        $this->assertSame([null, null, null, 1], $this->breakoutAges(2, [200, 100, 105, 110]));
    }

    public function test_出来高倍率は当日をその前のm本の平均で割る(): void
    {
        $history = new PriceHistory([2], [], null, 3);
        foreach ([['100', '1000'], ['100', '2000'], ['100', '3000']] as [$close, $volume]) {
            $history->push($close, $volume);
        }
        $this->assertNull($history->volumeRatio()); // 前の 3 本がまだない

        $history->push('100', '5000');
        // 5000 ÷ ((1000 + 2000 + 3000) ÷ 3) = 2.5
        $this->assertSame(0, bccomp('2.5', $history->volumeRatio(), 10));

        $history->push('100', null);
        $this->assertNull($history->volumeRatio()); // 当日の出来高がない
    }

    public function test_平均出来高が0なら出来高倍率は計算できない(): void
    {
        $history = new PriceHistory([2], [], null, 2);
        foreach (['0', '0', '100'] as $volume) {
            $history->push('100', $volume);
        }

        $this->assertNull($history->volumeRatio());
    }

    public function test_値動きの大きさ20日60日と前日比は事前計算の値と同じ(): void
    {
        $closes = [];
        for ($i = 0; $i < 150; $i++) {
            $closes[] = round(1000 + 40 * sin($i / 3) + 7 * cos($i * 1.7) + 2 * $i, 1);
        }
        // 1 つの履歴で 20 日と 60 日の両方を出す（条件と並べ方で別の日数を使えるように）
        $history = new PriceHistory([5], changeWindow: 60);
        $metrics = (new \App\Domain\Metrics\DailyMetricsCalculator)->calculate(array_map(fn ($c, $i) => [
            'date' => "d{$i}", 'open' => $c, 'high' => $c, 'low' => $c, 'close' => $c, 'volume' => 1000,
        ], $closes, array_keys($closes)));

        foreach ($closes as $i => $close) {
            $history->push((string) $close);
            foreach (['volatility20' => fn () => $history->volatility(20), 'volatility60' => fn () => $history->volatility(60), 'change_rate' => fn () => $history->changeRate()] as $column => $get) {
                $expected = $metrics[$i][$column];
                $actual = $get();
                $this->assertSame($expected === null, $actual === null, "日 {$i} {$column}");
                if ($expected !== null) {
                    $this->assertEqualsWithDelta($expected, (float) $actual, 1e-8, "日 {$i} {$column}");
                }
            }
        }
        // 持っている日数より長い値動き・使わない履歴は null
        $this->assertNull($history->volatility(61));
        $this->assertNull((new PriceHistory([5]))->volatility(20));
        $this->assertNull((new PriceHistory([5]))->changeRate());
    }

    public function test_MA上昇率は事前計算の値と同じで売買代金は当日の値(): void
    {
        $closes = [];
        for ($i = 0; $i < 120; $i++) {
            $closes[] = round(800 + 30 * sin($i / 4) + 3 * $i, 1);
        }
        $periods = \App\Domain\Metrics\DailyMetricsCalculator::MA_PERIODS;
        $history = new PriceHistory($periods);
        $metrics = (new \App\Domain\Metrics\DailyMetricsCalculator)->calculate(array_map(fn ($c, $i) => [
            'date' => "d{$i}", 'open' => $c, 'high' => $c, 'low' => $c, 'close' => $c, 'volume' => 1000,
        ], $closes, array_keys($closes)));

        foreach ($closes as $i => $close) {
            $history->push((string) $close, '1000', (string) (1_000_000 + $i));
            foreach ($periods as $p) {
                $expected = $metrics[$i]["ma{$p}_rate"];
                $actual = $history->rate($p);
                $this->assertSame($expected === null, $actual === null, "日 {$i} MA{$p}");
                if ($expected !== null) {
                    $this->assertEqualsWithDelta($expected, (float) $actual, 1e-8, "日 {$i} MA{$p}");
                }
            }
            $this->assertSame((string) (1_000_000 + $i), $history->turnover());
        }
        $history->push('1000');
        $this->assertNull($history->turnover()); // 売買代金がない日は null
    }
}

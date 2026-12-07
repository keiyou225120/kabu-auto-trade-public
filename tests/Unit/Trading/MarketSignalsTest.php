<?php

namespace Tests\Unit\Trading;

use App\Domain\Trading\MarketSignals;
use PHPUnit\Framework\TestCase;

/**
 * 相場の合図（2026-11-25、もしもの時の決まり）
 */
class MarketSignalsTest extends TestCase
{
    public function test_前日比が3パーセント以上の下げで合図(): void
    {
        $this->assertEqualsWithDelta(-3.0, MarketSignals::change(2000.0, 1940.0), 1e-9);
        $this->assertTrue(MarketSignals::isDrop(MarketSignals::change(2000.0, 1940.0)));   // ちょうど −3%
        $this->assertFalse(MarketSignals::isDrop(MarketSignals::change(2000.0, 1941.0)));  // −2.95%
        $this->assertFalse(MarketSignals::isDrop(MarketSignals::change(null, 1900.0)));    // 前日がない
    }

    public function test_直近40営業日のうち200日線より下の日数と_線を越えた最初の日(): void
    {
        $this->assertNull(MarketSignals::movingAverage(array_fill(0, 199, 100.0)));
        $this->assertSame(150.5, MarketSignals::movingAverage([...array_fill(0, 10, 1.0), ...range(51, 250)])); // 直近 200 日（51〜250）の平均
        $this->assertNull(MarketSignals::daysBelow(array_fill(0, 238, 100.0)));  // 40 日分の 200 日線を出せない
        // 200 日ずっと 100、そのあと 40 日のうち最後の 30 日が 90（200 日線より下）
        $closes = [...array_fill(0, 210, 100.0), ...array_fill(0, 30, 90.0)];
        $this->assertSame(30, MarketSignals::daysBelow($closes));
        $this->assertSame(29, MarketSignals::daysBelow(array_slice($closes, 0, -1)));
        $this->assertTrue(MarketSignals::crossedLevel2(30, 29));   // 線を越えた最初の日
        $this->assertFalse(MarketSignals::crossedLevel2(31, 30));  // 2 日目からは出さない
        $this->assertFalse(MarketSignals::crossedLevel2(29, 28));
    }

    public function test_線の内側に戻ってからまた越えたらもう一度出す(): void
    {
        // 日ごとの「40 日中、200 日線の下の日数」が 28 → 30 → 31 → 29 → 30 と動いたとき、出るのは 30 になった 2 回だけ
        $days = [28, 30, 31, 29, 30];
        $fired = [];
        foreach ($days as $i => $today) {
            $fired[] = MarketSignals::crossedLevel2($today, $days[$i - 1] ?? null);
        }
        $this->assertSame([false, true, false, false, true], $fired);
    }
}

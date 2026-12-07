<?php

namespace Tests\Unit\Backtest;

use App\Domain\Backtest\BacktestCondition;
use App\Domain\Backtest\DayDecider;
use PHPUnit\Framework\TestCase;

/**
 * 判断の日の決め方（2026-11-24、週末だけを追加）
 */
class DayDeciderTest extends TestCase
{
    public function test_判断の日は毎日_週末だけ_月末だけで決まる(): void
    {
        $is = fn (string $f, string $d, ?string $next) => DayDecider::isDecisionDay($f, $d, $next);

        $this->assertTrue($is(BacktestCondition::DECISION_DAILY, '2026-11-18', '2026-11-19'));
        // 週末だけ：次の営業日が別の週なら。金曜が休みなら木曜、年をまたぐ週も同じ週として数える
        $this->assertTrue($is(BacktestCondition::DECISION_WEEK_END, '2026-11-20', '2026-11-24'));   // 金 → 火（月は休み）
        $this->assertFalse($is(BacktestCondition::DECISION_WEEK_END, '2026-11-19', '2026-11-20'));
        $this->assertTrue($is(BacktestCondition::DECISION_WEEK_END, '2026-04-30', '2026-05-07'));   // 木（金は休み）
        $this->assertFalse($is(BacktestCondition::DECISION_WEEK_END, '2025-12-30', '2026-01-02'));  // 火 → 金（同じ週）
        // 月末だけ：次の営業日が別の月なら
        $this->assertTrue($is(BacktestCondition::DECISION_MONTH_END, '2026-10-30', '2026-11-02'));
        $this->assertFalse($is(BacktestCondition::DECISION_MONTH_END, '2026-10-29', '2026-10-30'));
        // 次の営業日がわからない（データの最後の日）ときは判断の日とみなす（今までのバックテストと同じ）
        $this->assertTrue($is(BacktestCondition::DECISION_MONTH_END, '2026-10-29', null));
    }
}

<?php

namespace Tests\Unit\Backtest;

use App\Domain\Backtest\Budget;
use PHPUnit\Framework\TestCase;

class BudgetTest extends TestCase
{
    public function test_予算は運用金額を銘柄数で割って円未満を切り捨てる(): void
    {
        $this->assertSame(333_333, Budget::perStock(1_000_000, 3));
        $this->assertSame(200_000, Budget::perStock(1_000_000, 5));
    }

    public function test_株価上限の最大値は予算を100で割って切り捨てる(): void
    {
        $this->assertSame(3_333, Budget::maxPrice(1_000_000, 3));
        $this->assertSame(1, Budget::maxPrice(199, 1));
        $this->assertSame(0, Budget::maxPrice(99, 1));
    }
}

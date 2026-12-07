<?php

namespace Tests\Unit\MarketData;

use App\Domain\MarketData\MarketHistory;
use PHPUnit\Framework\TestCase;

class MarketHistoryTest extends TestCase
{
    public function test_その日より前に始まったいちばん新しい区間の区分で履歴より前は最初の区分(): void
    {
        $periods = [['market_code' => '0101', 'start_date' => '2021-11-18'], ['market_code' => '0111', 'start_date' => '2022-04-04'], ['market_code' => '0112', 'start_date' => '2024-10-01']];
        $this->assertSame(
            ['2021-11-15' => '0101', '2022-04-01' => '0101', '2022-04-04' => '0111', '2024-09-30' => '0111', '2024-10-01' => '0112', '2026-11-18' => '0112'],
            MarketHistory::marketsOn($periods, ['2021-11-15', '2022-04-01', '2022-04-04', '2024-09-30', '2024-10-01', '2026-11-18']),
        );
        $this->assertSame(['2026-01-05' => null], MarketHistory::marketsOn([], ['2026-01-05']));
    }
}

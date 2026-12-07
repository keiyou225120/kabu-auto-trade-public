<?php

namespace Tests\Unit\Trading;

use App\Domain\Trading\ApiUsageWatch;
use PHPUnit\Framework\TestCase;

class ApiUsageWatchTest extends TestCase
{
    public function test_新しい方の日から数えて60日で注意75日で重い(): void
    {
        $this->assertSame(['since' => '2026-01-10', 'days' => 59, 'level' => null], ApiUsageWatch::check(['2026-01-10', null], '2026-03-10'));
        $this->assertSame('warn', ApiUsageWatch::check(['2026-01-10'], '2026-03-11')['level']);
        $this->assertSame('danger', ApiUsageWatch::check(['2026-01-10'], '2026-03-26')['level']);
        // 手で約定した日（新しい方）から数え直す
        $this->assertSame(['since' => '2026-03-20', 'days' => 6, 'level' => null], ApiUsageWatch::check(['2026-01-10', '2026-03-20'], '2026-03-26'));
        $this->assertSame(['since' => null, 'days' => null, 'level' => null], ApiUsageWatch::check([null], '2026-03-26'));
    }
}

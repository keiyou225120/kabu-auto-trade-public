<?php

namespace Tests\Unit\Metrics;

use App\Domain\Metrics\RecalcPlan;
use PHPUnit\Framework\TestCase;

class RecalcPlanTest extends TestCase
{
    public function test_日足が入った銘柄だけをいちばん古い日から計算し直す(): void
    {
        $this->assertSame(
            ['10010' => '2026-05-01', '20020' => '2026-11-17'],
            RecalcPlan::from(
                ['20020' => '2026-11-17', '10010' => '2026-11-17'],                  // 日足が入った・直された日
                ['10010' => '2026-05-01', '20020' => '2026-11-18', '99990' => '2024-01-05'], // 結果の列が決まっていない日（99990 は上場廃止で日足が入らない）
            ),
        );
    }
}

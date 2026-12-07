<?php

namespace Tests\Unit\Trading;

use App\Domain\Trading\Reconciliation;
use PHPUnit\Framework\TestCase;

class ReconciliationTest extends TestCase
{
    public function test_合わない理由を見分ける(): void
    {
        $diffs = Reconciliation::compare(
            ['7203' => 100, '6758' => 200, '9984' => 300, '8306' => 100],
            ['7203' => 100, '6758' => 600, '8306' => 50, '4063' => 100],
        );
        $this->assertSame([
            ['symbol' => '4063', 'ledger' => 0, 'broker' => 100, 'kind' => 'not_in_ledger'],
            ['symbol' => '6758', 'ledger' => 200, 'broker' => 600, 'kind' => 'split', 'ratio' => 3],
            ['symbol' => '8306', 'ledger' => 100, 'broker' => 50, 'kind' => 'quantity'],
            ['symbol' => '9984', 'ledger' => 300, 'broker' => 0, 'kind' => 'manual_sold'],
        ], $diffs);
        $this->assertSame([], Reconciliation::compare(['7203' => 100], ['7203' => 100]));
    }
}

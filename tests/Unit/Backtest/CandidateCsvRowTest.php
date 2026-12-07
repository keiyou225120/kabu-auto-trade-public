<?php

namespace Tests\Unit\Backtest;

use App\Domain\Backtest\BacktestCondition;
use App\Domain\Backtest\BacktestEngine;
use App\Domain\Backtest\CandidateCsvRow;
use PHPUnit\Framework\TestCase;

class CandidateCsvRowTest extends TestCase
{
    private function condition(): BacktestCondition
    {
        return BacktestCondition::fromSnapshot([
            'capital' => 1_000_000, 'target_holdings' => 5, 'buy_timing' => 'open', 'sell_timing' => 'open',
            'buy_mas' => [['period' => 5, 'min_rate' => '0.5', 'weight' => '1.5'], ['period' => 25, 'min_rate' => '-0.2', 'weight' => '1']],
            'buy_relations' => [], 'price_max' => 2000, 'price_min' => null, 'sell_rank_enabled' => true, 'sell_rank_n' => 10,
        ]);
    }

    private function row(array $values): array
    {
        return array_combine(CandidateCsvRow::headers(), $values);
    }

    private const CANDIDATE = ['code' => '36560', 'rank' => 3, 'score' => '4.27', 'rates' => [5 => '1.2094', 25 => '0.3333333'], 'close' => '262.000000', 'decision' => 'buy', 'skip_reason' => null];

    public function test_見出しは56列で値も同じ数(): void
    {
        $this->assertCount(56, CandidateCsvRow::headers());
        $this->assertCount(56, CandidateCsvRow::values($this->condition(), '2025-09-17', 412, self::CANDIDATE, ['name' => 'ＫＬａｂ', 'market' => 'グロース'], null, null, null, null));
    }

    public function test_買って売った行は売りの結果まで並ぶ(): void
    {
        $row = $this->row(CandidateCsvRow::values(
            $this->condition(), '2025-09-17', 412, self::CANDIDATE, ['name' => 'ＫＬａｂ', 'market' => 'グロース'],
            ['id' => 123, 'no' => 12, 'side' => 'buy', 'execution_date' => '2025-09-18', 'price' => '262.000000', 'quantity' => 3500],
            ['side' => 'sell', 'decision_date' => '2025-09-18', 'execution_date' => '2025-09-19', 'price' => '207', 'pnl' => '-192500.000000', 'reason' => 'A：圏外'],
            1, null,
        ));

        $this->assertSame(['2025/09/17', '3656', 'ＫＬａｂ', 'グロース', 3, 412, '262'], [$row['判断日'], $row['銘柄コード'], $row['銘柄名'], $row['市場'], $row['順位'], $row['通過銘柄数'], $row['判断日の終値']]);
        $this->assertSame([5, '0.5', '1.209', '1.5', '1.814'], [$row['MA1_期間'], $row['MA1_最低上昇率'], $row['MA1_上昇率'], $row['MA1_係数'], $row['MA1_点数']]);
        $this->assertSame([25, '-0.2', '0.333', '1', '0.333'], [$row['MA2_期間'], $row['MA2_最低上昇率'], $row['MA2_上昇率'], $row['MA2_係数'], $row['MA2_点数']]);
        $this->assertNull($row['MA3_期間']); // 設定が 2 本なら MA3 以降は空欄
        $this->assertSame(['4.27', '買い', null, 12], [$row['最終点数'], $row['判定'], $row['買わなかった理由'], $row['取引番号']]);
        $this->assertSame(['2025/09/18', '262', 3500, '917000'], [$row['買い約定日'], $row['買値'], $row['株数'], $row['買付額']]);
        $this->assertSame(['売り', '2025/09/18', '2025/09/19', '207', 1, '-192500', '-20.99', '負け', 'A：圏外'],
            [$row['売りの区分'], $row['売りの判断日'], $row['売り約定日'], $row['売値'], $row['保有日数'], $row['取引損益'], $row['損益率'], $row['勝敗'], $row['売り理由']]);
    }

    public function test_買わなかった行は理由だけで売買の列は空欄(): void
    {
        $candidate = ['decision' => 'skip', 'skip_reason' => BacktestEngine::SKIP_NO_SLOT] + self::CANDIDATE;
        $row = $this->row(CandidateCsvRow::values($this->condition(), '2025-09-17', 412, $candidate, ['name' => 'x', 'market' => 'プライム'], null, null, null, null));

        $this->assertSame(['買わず', '空き枠なし', null], [$row['判定'], $row['買わなかった理由'], $row['取引番号']]);
        $this->assertNull($row['買い約定日']);
        $this->assertNull($row['勝敗']);
    }

    public function test_終了時点で売っていなければ終了日の終値で評価して未決済(): void
    {
        $row = $this->row(CandidateCsvRow::values(
            $this->condition(), '2026-07-30', 10, self::CANDIDATE, ['name' => 'x', 'market' => 'プライム'],
            ['id' => 9, 'no' => 3, 'side' => 'buy', 'execution_date' => '2026-07-31', 'price' => '100', 'quantity' => 200],
            null, 2, '110.5',
        ));

        $this->assertSame(['未売却', null, '110.5', '2100', '10.50', '未決済'], [$row['売りの区分'], $row['売り約定日'], $row['売値'], $row['取引損益'], $row['損益率'], $row['勝敗']]);
    }

    public function test_翌日に約定価格がなかった買いは買い見送り(): void
    {
        $row = $this->row(CandidateCsvRow::values(
            $this->condition(), '2025-09-17', 412, self::CANDIDATE, ['name' => 'x', 'market' => 'プライム'],
            ['id' => 5, 'no' => null, 'side' => 'buy_skipped', 'execution_date' => '2025-09-18', 'price' => null, 'quantity' => 100], null, null, null,
        ));

        $this->assertSame(['買い見送り', null, null], [$row['判定'], $row['取引番号'], $row['買い約定日']]);
    }
}

<?php

namespace Tests\Unit\Backtest;

use App\Domain\Backtest\MarketAverage;
use App\Domain\Backtest\Num;
use App\Domain\Backtest\PerformanceStats;
use PHPUnit\Framework\TestCase;

class PerformanceStatsTest extends TestCase
{
    private function daily(array $values): array
    {
        return array_map(fn ($v, $i) => ['date' => sprintf('2025-01-%02d', $i + 1), 'cumulative_pnl' => $v], $values, array_keys($values));
    }

    public function test_利益と損失の合計とPFと平均と勝率(): void
    {
        $stats = PerformanceStats::calculate(['300', '-100', '0', '100', '-50.5'], []);

        $this->assertSame(5, $stats['closed_count']);
        $this->assertSame([2, 2, 1], [$stats['win_count'], $stats['loss_count'], $stats['draw_count']]);
        $this->assertSame(0, bccomp('400', $stats['gross_profit'], 6));
        $this->assertSame(0, bccomp('-150.5', $stats['gross_loss'], 6));
        $this->assertSame('2.66', $stats['profit_factor']);           // 400 ÷ 150.5 ＝ 2.657…
        $this->assertSame(0, bccomp('200', $stats['average_win'], 6));  // 引き分けは平均に入れない
        $this->assertSame(0, bccomp('-75.25', $stats['average_loss'], 6));
        $this->assertSame('40.0', $stats['win_rate']);                // 2 勝 ÷ 5 件（引き分けも分母）
    }

    public function test_損失がなければPFは計算しない(): void
    {
        $stats = PerformanceStats::calculate(['100', '0'], []);

        $this->assertNull($stats['profit_factor']);
        $this->assertNull($stats['average_loss']);
        $this->assertSame('50.0', $stats['win_rate']);
    }

    public function test_取引がなければ勝率と平均は計算しない(): void
    {
        $stats = PerformanceStats::calculate([], []);

        $this->assertSame(0, $stats['closed_count']);
        $this->assertNull($stats['win_rate']);
        $this->assertNull($stats['average_win']);
        $this->assertNull($stats['profit_factor']);
    }

    public function test_最大ドローダウンはそれまでの最高値からの最大の下げ幅(): void
    {
        // 山 300（01-03）→ 底 −50（01-05）で 350。後の山 400 → 250 の 150 より大きい
        $dd = PerformanceStats::calculate([], $this->daily([100, 300, 200, -50, 400, 250]))['max_drawdown'];

        $this->assertSame(0, bccomp('350', $dd['amount'], 6));
        $this->assertSame(['2025-01-02', '2025-01-04'], [$dd['peak_date'], $dd['bottom_date']]);
    }

    public function test_開始時点の0円も最高値に含める(): void
    {
        $dd = PerformanceStats::calculate([], $this->daily([-100, -300, -200]))['max_drawdown'];

        $this->assertSame(0, bccomp('300', $dd['amount'], 6));
        $this->assertNull($dd['peak_date']); // 開始時
        $this->assertSame('2025-01-02', $dd['bottom_date']);
    }

    public function test_下げがなければ0円(): void
    {
        $dd = PerformanceStats::calculate([], $this->daily([0, 100, 100, 200]))['max_drawdown'];

        $this->assertSame(0, bccomp('0', $dd['amount'], 6));
        $this->assertNull($dd['bottom_date']);
    }

    /** 売却済み取引 1 件（extended() の入力の形） */
    private static function trade(string $buyDate, string $sellDate, string $pnl, string $amount = '100000', array $groups = [['group' => 'A', 'rank' => null, 'keep' => 1]], string $price = '100', string $side = 'sell'): array
    {
        return ['side' => $side, 'execution_date' => $sellDate, 'pnl' => $pnl, 'price' => $price, 'buy_date' => $buyDate, 'buy_amount' => $amount, 'reason' => ['groups' => $groups]];
    }

    private const DATES = ['2025-01-06', '2025-01-07', '2025-01-08', '2025-01-09', '2025-01-10'];

    private static function dayIndex(): array
    {
        return array_flip(self::DATES);
    }

    public function test_使ったお金は同時に持った買付額の合計の最大(): void
    {
        // 01-06〜01-08 に 10 万、01-07〜01-09 に 20 万 → 01-07 は 30 万。01-08 に 1 件目を売るのでその日は 20 万
        $closed = [self::trade('2025-01-06', '2025-01-08', '1000'), self::trade('2025-01-07', '2025-01-09', '1000', '200000')];
        // 01-09 に買って持ち続ける 25 万 → 01-09 は 20 万を売って 25 万
        $open = [['buy_date' => '2025-01-09', 'buy_amount' => '250000']];

        $this->assertSame(0, bccomp('300000', PerformanceStats::capitalUsed($closed, $open, self::DATES), 6));
    }

    public function test_同じ日に買って売った分は使ったお金に数えない(): void
    {
        $closed = [self::trade('2025-01-06', '2025-01-06', '-500')];

        $this->assertSame(0, bccomp('0', PerformanceStats::capitalUsed($closed, [], self::DATES), 6));
    }

    public function test_利回りと上位の勝ちを除いた損益(): void
    {
        $closed = [];
        foreach (['9000', '1000', '-3000', '7000', '5000', '3000', '2000'] as $pnl) {
            $closed[] = self::trade('2025-01-06', '2025-01-07', $pnl);
        }
        $stats = PerformanceStats::extended($closed, [], self::dayIndex(), self::DATES, '24000');

        // 7 件とも 01-06 に 10 万ずつ買って 01-07 に売る → 使ったお金 70 万、利回り 24000 ÷ 700000
        $this->assertSame('3.43', Num::round($stats['return_rate'], 2));
        // 上位 5 回の勝ち：9000 + 7000 + 5000 + 3000 + 2000 = 26000
        $this->assertSame([5, '-2000'], [$stats['top_wins_count'], Num::round($stats['pnl_without_top_wins'], 0)]);
    }

    public function test_保有日数と最大連敗数(): void
    {
        $closed = [
            self::trade('2025-01-06', '2025-01-07', '100'),  // 勝ち 1 日
            self::trade('2025-01-06', '2025-01-08', '-100'), // 負け 2 日
            self::trade('2025-01-06', '2025-01-09', '0'),    // 引き分け 3 日（連敗を切らない）
            self::trade('2025-01-06', '2025-01-10', '-100'), // 負け 4 日
            self::trade('2025-01-09', '2025-01-10', '-100'), // 負け 1 日
            self::trade('2025-01-10', '2025-01-10', '50'),   // 勝ち 0 日
        ];
        $stats = PerformanceStats::extended($closed, [], self::dayIndex(), self::DATES, '-150');

        $this->assertSame(['1.8', '0.5', '2.3'], [$stats['average_holding_days'], $stats['average_holding_days_win'], $stats['average_holding_days_loss']]);
        $this->assertSame(3, $stats['max_losing_streak']);
    }

    public function test_売った理由ごとの件数と平均損益(): void
    {
        $closed = [
            self::trade('2025-01-06', '2025-01-07', '-1000', groups: [['group' => 'F', 'kind' => 'stop', 'line' => '95', 'gap' => false]]),
            self::trade('2025-01-06', '2025-01-07', '3000', groups: [['group' => 'F', 'kind' => 'take', 'line' => '110', 'gap' => false]]),
            self::trade('2025-01-06', '2025-01-08', '-2000', groups: [['group' => 'A', 'rank' => null, 'keep' => 1], ['group' => 'E', 'days' => 2, 'limit' => 2]]),
            self::trade('2025-01-06', '2025-01-08', '500', groups: [], side: 'delist'),
        ];
        $stats = PerformanceStats::extended($closed, [], self::dayIndex(), self::DATES, '500');

        $this->assertSame(['A', 'E', 'F_take', 'F_stop', 'delist'], array_keys($stats['by_reason']));
        $this->assertSame(1, $stats['by_reason']['A']['count']); // A と E が同時に成立 → 両方に 1 件ずつ
        $this->assertSame('-2000', Num::round($stats['by_reason']['E']['average'], 0));
        $this->assertSame('-1000', Num::round($stats['by_reason']['F_stop']['total'], 0));
    }

    public function test_トレーリングで売った売値が線を下回った平均(): void
    {
        $closed = [
            self::trade('2025-01-06', '2025-01-08', '-1', groups: [['group' => 'D', 'close' => '90', 'peak' => '100', 'line' => '90', 'pct' => '10']], price: '88.2'),  // −2%
            self::trade('2025-01-06', '2025-01-08', '-1', groups: [['group' => 'D', 'close' => '45', 'peak' => '50', 'line' => '45', 'pct' => '10']], price: '45.45'), // +1%
        ];
        $stats = PerformanceStats::extended($closed, [], self::dayIndex(), self::DATES, '-2');

        $this->assertSame([2, '-0.50'], [$stats['trailing_count'], Num::round($stats['trailing_gap_average'], 2)]);
    }

    public function test_取引がなければ利回りなどはnull(): void
    {
        $stats = PerformanceStats::extended([], [], self::dayIndex(), self::DATES, '0');

        $this->assertNull($stats['return_rate']);
        $this->assertNull($stats['average_holding_days']);
        $this->assertNull($stats['trailing_gap_average']);
        $this->assertSame([0, []], [$stats['max_losing_streak'], $stats['by_reason']]);
    }

    public function test_プライム平均は銘柄ごとの上昇率の単純平均(): void
    {
        // +10% と −20%、開始日に株価がない銘柄は入れない → (10 − 20) ÷ 2 = −5%
        $result = MarketAverage::equalWeightReturn([
            ['start' => '100', 'end' => '110'],
            ['start' => 50.0, 'end' => '40'],
            ['start' => null, 'end' => '999'],
        ]);

        $this->assertSame(['-5.00', 2], [Num::round($result['rate'], 2), $result['count']]);
        $this->assertSame(['rate' => null, 'count' => 0], MarketAverage::equalWeightReturn([]));
    }
}

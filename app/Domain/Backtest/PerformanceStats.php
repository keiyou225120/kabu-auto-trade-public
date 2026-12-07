<?php

namespace App\Domain\Backtest;

use App\Domain\MarketData\Decimal;

/**
 * 結果詳細に出す成績の指標（docs/03 §4.1）。DB を知らない純粋な計算。
 *
 * - 対象は売却済みの取引（売り・上場廃止決済）の取引損益
 * - 勝ち＝損益 > 0、負け＝損益 < 0、引き分け＝0 円
 * - 勝率＝勝ち ÷ 売却済み件数（引き分けも分母に入れる）
 * - 平均利益・平均損失は勝ち・負けそれぞれの平均（引き分けはどちらにも入れない）
 * - PF＝利益の合計 ÷ 損失の合計（絶対値）。損失が 0 円なら計算できないので null
 * - 最大ドローダウン＝累積損益（確定＋評価）のそれまでの最高値からの最大の下げ幅。開始時点の 0 円も最高値に含める
 */
final class PerformanceStats
{
    /**
     * @param  iterable<string|int|float|null>  $pnls  売却済み取引の損益
     * @param  iterable<array{date: string, cumulative_pnl: string|int|float}>  $daily  日ごとの累積損益（古い順）
     * @return array<string, mixed>
     */
    public static function calculate(iterable $pnls, iterable $daily): array
    {
        $grossProfit = $grossLoss = '0';
        $wins = $losses = $draws = 0;
        foreach ($pnls as $pnl) {
            $pnl = self::decimal($pnl);
            $sign = bccomp($pnl, '0', Num::SCALE);
            if ($sign > 0) {
                $wins++;
                $grossProfit = bcadd($grossProfit, $pnl, Num::SCALE);
            } elseif ($sign < 0) {
                $losses++;
                $grossLoss = bcadd($grossLoss, $pnl, Num::SCALE);
            } else {
                $draws++;
            }
        }
        $closed = $wins + $losses + $draws;
        $absLoss = ltrim($grossLoss, '-');

        return [
            'closed_count' => $closed,
            'win_count' => $wins,
            'loss_count' => $losses,
            'draw_count' => $draws,
            'gross_profit' => $grossProfit,
            'gross_loss' => $grossLoss,
            'profit_factor' => bccomp($absLoss, '0', Num::SCALE) === 0 ? null : Num::round(bcdiv($grossProfit, $absLoss, Num::SCALE), 2),
            'average_win' => $wins === 0 ? null : bcdiv($grossProfit, (string) $wins, Num::SCALE),
            'average_loss' => $losses === 0 ? null : bcdiv($grossLoss, (string) $losses, Num::SCALE),
            'win_rate' => $closed === 0 ? null : Num::round(bcdiv(bcmul((string) $wins, '100', Num::SCALE), (string) $closed, Num::SCALE), 1),
            'max_drawdown' => self::maxDrawdown($daily),
        ];
    }

    /** 売った理由の区分（成績の「売った理由ごと」の行の並び順） */
    public const REASONS = ['A', 'B', 'C', 'D', 'E', 'F_take', 'F_stop', 'delist'];

    /** 上位何回の勝ちを除くか */
    public const TOP_WINS = 5;

    /**
     * 第3弾で足した指標（docs/03 §4.1）。
     *
     * @param  list<array{side: string, execution_date: string, pnl: string|int|float, price: string|int|float, buy_date: string, buy_amount: string|int|float, reason: ?array}>  $closed
     *   売却済み取引（売り・上場廃止決済）。約定日の古い順（同じ日は記録順）
     * @param  list<array{buy_date: string, buy_amount: string|int|float}>  $open  終了時点で持っている保有
     * @param  array<string, int>  $dayIndex  日付 => 営業日の通し番号（保有日数を数える）
     * @param  list<string>  $dates  バックテスト期間の営業日（古い順）
     * @param  string|int|float  $finalCumulative  最終の累積損益（確定＋評価）
     * @return array<string, mixed>
     */
    public static function extended(array $closed, array $open, array $dayIndex, array $dates, string|int|float $finalCumulative): array
    {
        $final = self::decimal($finalCumulative);
        $capital = self::capitalUsed($closed, $open, $dates);

        // 上位 5 回の勝ち（利益の大きい順）を除いた損益
        $wins = array_values(array_filter(array_map(fn ($t) => self::decimal($t['pnl']), $closed), fn ($p) => bccomp($p, '0', Num::SCALE) > 0));
        usort($wins, fn ($a, $b) => bccomp($b, $a, Num::SCALE));
        $topWins = array_reduce(array_slice($wins, 0, self::TOP_WINS), fn ($sum, $p) => bcadd($sum, $p, Num::SCALE), '0');

        // 保有日数（買った日から売った日までの営業日数）と連敗
        $holding = ['all' => [], 'win' => [], 'loss' => []];
        $streak = $maxStreak = 0;
        $byReason = [];
        $trailingGaps = [];
        foreach ($closed as $t) {
            $pnl = self::decimal($t['pnl']);
            $sign = bccomp($pnl, '0', Num::SCALE);
            if (isset($dayIndex[$t['execution_date']], $dayIndex[$t['buy_date']])) {
                $days = $dayIndex[$t['execution_date']] - $dayIndex[$t['buy_date']];
                $holding['all'][] = $days;
                if ($sign !== 0) {
                    $holding[$sign > 0 ? 'win' : 'loss'][] = $days;
                }
            }
            // 引き分け（0 円）は連敗を切らない
            if ($sign < 0) {
                $maxStreak = max($maxStreak, ++$streak);
            } elseif ($sign > 0) {
                $streak = 0;
            }

            foreach (self::reasonKeys($t) as $key) {
                $byReason[$key] ??= ['count' => 0, 'total' => '0'];
                $byReason[$key]['count']++;
                $byReason[$key]['total'] = bcadd($byReason[$key]['total'], $pnl, Num::SCALE);
            }

            // トレーリング（D）で売った取引：売値が線をどれだけ下回ったか（%）
            foreach ($t['reason']['groups'] ?? [] as $group) {
                if (($group['group'] ?? null) === 'D' && bccomp((string) $group['line'], '0', Num::SCALE) > 0) {
                    $price = self::decimal($t['price']);
                    $trailingGaps[] = bcdiv(bcmul(bcsub($price, (string) $group['line'], Num::SCALE), '100', Num::SCALE), (string) $group['line'], Num::SCALE);
                }
            }
        }

        $reasons = [];
        foreach (self::REASONS as $key) {
            if (isset($byReason[$key])) {
                $reasons[$key] = $byReason[$key] + ['average' => bcdiv($byReason[$key]['total'], (string) $byReason[$key]['count'], Num::SCALE)];
            }
        }

        $average = fn (array $values) => $values === [] ? null : Num::round(bcdiv((string) array_sum($values), (string) count($values), Num::SCALE), 1);

        return [
            'capital_used' => $capital,
            'return_rate' => bccomp($capital, '0', Num::SCALE) === 0 ? null : bcdiv(bcmul($final, '100', Num::SCALE), $capital, Num::SCALE),
            'top_wins_count' => min(count($wins), self::TOP_WINS),
            'top_wins_total' => $topWins,
            'pnl_without_top_wins' => bcsub($final, $topWins, Num::SCALE),
            'average_holding_days' => $average($holding['all']),
            'average_holding_days_win' => $average($holding['win']),
            'average_holding_days_loss' => $average($holding['loss']),
            'max_losing_streak' => $maxStreak,
            'by_reason' => $reasons,
            'trailing_count' => count($trailingGaps),
            'trailing_gap_average' => $trailingGaps === [] ? null
                : bcdiv(array_reduce($trailingGaps, fn ($sum, $g) => bcadd($sum, $g, Num::SCALE), '0'), (string) count($trailingGaps), Num::SCALE),
        ];
    }

    /**
     * 使ったお金 ＝ 各営業日の終わりに持っている銘柄の「買値 × 株数」の合計の、期間中の最大値（時価ではなく買った金額で数える）
     *
     * @param  list<array{execution_date: string, buy_date: string, buy_amount: string|int|float}>  $closed
     * @param  list<array{buy_date: string, buy_amount: string|int|float}>  $open
     * @param  list<string>  $dates
     */
    public static function capitalUsed(array $closed, array $open, array $dates): string
    {
        // 日ごとの増減：買った日に ＋、売った日に −（同じ日に買って売った分は 0 になる）
        $changes = [];
        foreach ([...$closed, ...$open] as $t) {
            $amount = self::decimal($t['buy_amount']);
            $changes[$t['buy_date']] = bcadd($changes[$t['buy_date']] ?? '0', $amount, Num::SCALE);
            if (isset($t['execution_date'])) {
                $changes[$t['execution_date']] = bcsub($changes[$t['execution_date']] ?? '0', $amount, Num::SCALE);
            }
        }

        $held = $max = '0';
        foreach ($dates as $date) {
            $held = bcadd($held, $changes[$date] ?? '0', Num::SCALE);
            if (bccomp($held, $max, Num::SCALE) > 0) {
                $max = $held;
            }
        }

        return $max;
    }

    /**
     * 売った理由の区分。1 つの取引で複数のグループが成立していれば、それぞれに数える
     *
     * @return list<string>
     */
    private static function reasonKeys(array $trade): array
    {
        if ($trade['side'] === 'delist') {
            return ['delist'];
        }

        return array_values(array_unique(array_map(
            fn ($g) => $g['group'] === 'F' ? 'F_'.$g['kind'] : $g['group'],
            $trade['reason']['groups'] ?? [],
        )));
    }

    /**
     * @param  iterable<array{date: string, cumulative_pnl: string|int|float}>  $daily
     * @return array{amount: string, peak_date: ?string, bottom_date: ?string} 下げがなければ amount は 0、日付は null
     */
    private static function maxDrawdown(iterable $daily): array
    {
        $peak = '0';
        $peakDate = null; // 開始時点（0 円）が最高値のときは null
        $result = ['amount' => '0', 'peak_date' => null, 'bottom_date' => null];

        foreach ($daily as $day) {
            $value = self::decimal($day['cumulative_pnl']);
            if (bccomp($value, $peak, Num::SCALE) > 0) {
                $peak = $value;
                $peakDate = $day['date'];

                continue;
            }
            $drop = bcsub($peak, $value, Num::SCALE);
            if (bccomp($drop, $result['amount'], Num::SCALE) > 0) {
                $result = ['amount' => $drop, 'peak_date' => $peakDate, 'bottom_date' => $day['date']];
            }
        }

        return $result;
    }

    private static function decimal(string|int|float|null $value): string
    {
        // SQLite は小数を浮動小数点で返すことがあるので、10 進数の文字列にそろえる
        return Decimal::normalize($value ?? 0, Num::SCALE);
    }
}

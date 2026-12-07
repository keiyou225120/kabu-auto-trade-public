<?php

namespace App\Domain\Backtest;

/**
 * 売り判定（docs/02 §4、03 §3.2）。
 * グループ内は AND、グループ間は OR。OFF のグループは判定しない。
 * A〜E は判断日の終値で判断し、翌営業日に売る。F は日中に売るので BracketJudge で判定する。
 */
final class SellJudge
{
    public function __construct(private readonly BacktestCondition $condition) {}

    /**
     * 判断日にデータがある保有銘柄を判定する。
     * 売るなら成立したグループの理由の配列、売らないなら null を返す。
     * F（利確・損切り）は日中に判定するので、ここでは扱わない（BracketJudge）
     *
     * @param  int|null  $rank  判断日の順位。スクリーニング不通過（圏外）なら null
     * @param  string|null  $peak  買ってからの最高値（買値と、買った後の終値の最高値）。D で使う
     * @param  int|null  $heldDays  買った日を 0 日目として、判断日が何営業日目か。E で使う
     * @return list<array<string, mixed>>|null
     */
    public function judge(PriceHistory $history, ?int $rank, ?string $peak = null, ?int $heldDays = null): ?array
    {
        $reasons = array_values(array_filter([
            $this->rankGroup($rank),
            $this->maChangeGroup($history),
            $this->crossGroup($history),
            $this->trailingGroup($history, $peak),
            $this->timeGroup($heldDays),
        ]));

        return $reasons === [] ? null : $reasons;
    }

    /** A：順位が N より下、または圏外 */
    private function rankGroup(?int $rank): ?array
    {
        $n = $this->condition->sellRankN;
        if ($n === null || ($rank !== null && $rank <= $n)) {
            return null;
        }

        return ['group' => 'A', 'rank' => $rank, 'keep' => $n];
    }

    /** B：すべての MA 変化率が売り基準以下。MA を計算できない条件は不成立 */
    private function maChangeGroup(PriceHistory $history): ?array
    {
        if ($this->condition->sellMaChanges === []) {
            return null;
        }

        $items = [];
        foreach ($this->condition->sellMaChanges as $change) {
            $rate = $history->rate($change['period']);
            if ($rate === null || Num::compare($rate, $change['threshold']) > 0) {
                return null;
            }
            $items[] = ['period' => $change['period'], 'rate' => Num::round($rate, 3), 'threshold' => $change['threshold']];
        }

        return ['group' => 'B', 'items' => $items];
    }

    /** C：すべての組で MA(a) ＜ MA(b)。MA を計算できない条件は不成立 */
    private function crossGroup(PriceHistory $history): ?array
    {
        if ($this->condition->sellCrosses === []) {
            return null;
        }

        foreach ($this->condition->sellCrosses as $cross) {
            $a = $history->ma($cross['a']);
            $b = $history->ma($cross['b']);
            if ($a === null || $b === null || Num::compare($a, $b) >= 0) {
                return null;
            }
        }

        return ['group' => 'C', 'items' => $this->condition->sellCrosses];
    }

    /** D：判断日の終値 ≤ 最高値 × (1 − Y%) */
    private function trailingGroup(PriceHistory $history, ?string $peak): ?array
    {
        $pct = $this->condition->sellTrailingPct;
        $close = $history->close();
        if ($pct === null || $peak === null || $close === null) {
            return null;
        }

        $line = bcmul($peak, bcsub('1', bcdiv($pct, '100', Num::SCALE), Num::SCALE), Num::SCALE);
        if (Num::compare($close, $line) > 0) {
            return null;
        }

        return ['group' => 'D', 'close' => $close, 'peak' => $peak, 'line' => Num::round($line, 4), 'pct' => $pct];
    }

    /** E：買った日を 0 日目として、判断日が N 日目以降 */
    private function timeGroup(?int $heldDays): ?array
    {
        $n = $this->condition->sellTimeDays;
        if ($n === null || $heldDays === null || $heldDays < $n) {
            return null;
        }

        return ['group' => 'E', 'days' => $heldDays, 'limit' => $n];
    }
}

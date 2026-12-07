<?php

namespace App\Domain\Metrics;

/**
 * 事前計算の値（docs/03 §14）を、1 銘柄の日足から計算する。DB を知らない純粋なクラス。
 *
 * - 判断に使える値：終値・前日比、MA5〜100（5 刻み）とその 1 日あたりの上昇率、出来高倍率（20 日）、値動きの大きさ（20・60 日）。
 *   MA と上昇率はアプリの PriceHistory と同じ式。計算できない日は null
 * - 買った場合の結果（result_ で始まる）：その日の終値で判断し、翌営業日の始値で買った場合。未来のデータを使うので、買い条件には使わない
 *
 * 集計用なので、値は float（小数）で計算する。バックテスト本体（bcmath）とは別物
 */
final class DailyMetricsCalculator
{
    /** MA の期間（5、10 … 100） */
    public const MA_PERIODS = [5, 10, 15, 20, 25, 30, 35, 40, 45, 50, 55, 60, 65, 70, 75, 80, 85, 90, 95, 100];

    /** 買った日（0 日目）から何営業日後の終値で騰落率を測るか */
    public const RETURN_DAYS = [5, 10, 20, 60];

    /** トレーリングの幅（%） */
    public const TRAILING = [3, 5, 8, 10, 15, 20];

    /** 出来高倍率の期間（前の 20 営業日の平均。当日を含まない） */
    public const VOLUME_PERIOD = 20;

    /** 値動きの大きさ：直近何日の前日比の標準偏差か */
    public const VOLATILITY_PERIODS = [20, 60];

    /** 最大上昇率・最大下落率を見る期間（買った日を 0 日目として、20 営業日後まで） */
    public const EXTREME_DAYS = 20;

    /**
     * @param  list<array{date: string, open: ?float, high: ?float, low: ?float, close: float, volume: ?float}>  $rows  古い順。終値のない日は入れない
     * @param  string|null  $from  この日より前の行は出さない（必要な行だけ計算し直すとき。2026-11-18）。
     *   MA などは全期間の値から同じ式で出すので、すべて作り直したときと同じ値になる
     * @return list<array<string, mixed>> 1 日 1 行（列名 => 値）
     */
    public function calculate(array $rows, ?string $from = null): array
    {
        $n = count($rows);
        $closes = array_column($rows, 'close');
        $prefix = [0.0];
        foreach ($closes as $i => $c) {
            $prefix[$i + 1] = $prefix[$i] + $c;
        }
        $ma = fn (int $i, int $p) => $i + 1 >= $p ? ($prefix[$i + 1] - $prefix[$i + 1 - $p]) / $p : null;
        $changes = [];
        for ($i = 1; $i < $n; $i++) {
            $changes[$i] = $closes[$i - 1] > 0 ? ($closes[$i] / $closes[$i - 1] - 1) * 100 : null;
        }

        $result = [];
        for ($i = 0; $i < $n; $i++) {
            if ($from !== null && $rows[$i]['date'] < $from) {
                continue;
            }
            $row = ['date' => $rows[$i]['date'], 'close' => $closes[$i], 'change_rate' => $changes[$i] ?? null];

            foreach (self::MA_PERIODS as $p) {
                $today = $ma($i, $p);
                $previous = $i >= 1 ? $ma($i - 1, $p) : null;
                $row["ma{$p}"] = $today;
                // 上昇率 ＝ (当日の MA − 前日の MA) ÷ 前日の MA × 100。前日の MA を出すには N + 1 本必要
                $row["ma{$p}_rate"] = $today !== null && $previous !== null && $previous > 0 ? ($today / $previous - 1) * 100 : null;
            }

            $row['volume_ratio'] = $this->volumeRatio($rows, $i);
            foreach (self::VOLATILITY_PERIODS as $p) {
                $row["volatility{$p}"] = $this->stdDev($changes, $i, $p);
            }

            $result[] = $row + $this->outcome($rows, $i);
        }

        return $result;
    }

    /** 当日の出来高 ÷ 前の 20 営業日の平均（アプリの PriceHistory::volumeRatio と同じ）。足りない・0 なら null */
    private function volumeRatio(array $rows, int $i): ?float
    {
        $m = self::VOLUME_PERIOD;
        if ($i < $m || $rows[$i]['volume'] === null) {
            return null;
        }
        $sum = 0.0;
        for ($k = $i - $m; $k < $i; $k++) {
            if ($rows[$k]['volume'] === null) {
                return null;
            }
            $sum += $rows[$k]['volume'];
        }

        return $sum > 0 ? $rows[$i]['volume'] * $m / $sum : null;
    }

    /** 直近 p 日（当日を含む）の前日比の標準偏差（標本：p − 1 で割る） */
    private function stdDev(array $changes, int $i, int $p): ?float
    {
        if ($i < $p) {
            return null;
        }
        $values = [];
        for ($k = $i - $p + 1; $k <= $i; $k++) {
            if (($changes[$k] ?? null) === null) {
                return null;
            }
            $values[] = $changes[$k];
        }
        $mean = array_sum($values) / $p;
        $squares = 0.0;
        foreach ($values as $v) {
            $squares += ($v - $mean) ** 2;
        }

        return sqrt($squares / ($p - 1));
    }

    /**
     * その日に判断して翌営業日の始値で買った場合の結果。翌営業日の始値がなければすべて null
     *
     * @return array<string, mixed>
     */
    private function outcome(array $rows, int $i): array
    {
        $empty = ['result_ret1' => null];
        foreach (self::RETURN_DAYS as $d) {
            $empty["result_ret{$d}"] = null;
        }
        $empty['result_max20'] = null;
        $empty['result_min20'] = null;
        foreach (self::TRAILING as $p) {
            $empty["result_tr{$p}_rate"] = null;
            $empty["result_tr{$p}_days"] = null;
            $empty["result_tr{$p}_open"] = null;
        }

        $b = $i + 1; // 買った日
        $buy = $rows[$b]['open'] ?? null;
        if ($buy === null || $buy <= 0) {
            return $empty;
        }
        $n = count($rows);
        $rate = fn (float $price) => ($price / $buy - 1) * 100;

        $out = $empty;
        $out['result_ret1'] = $rate($rows[$b]['close']); // 買った日の終値まで
        foreach (self::RETURN_DAYS as $d) {
            $out["result_ret{$d}"] = $b + $d < $n ? $rate($rows[$b + $d]['close']) : null;
        }

        // 0〜20 日目の高値の最高・安値の最低。20 日目までデータがなければ null（途中までの値は出さない）
        if ($b + self::EXTREME_DAYS < $n) {
            $high = -INF;
            $low = INF;
            for ($k = $b; $k <= $b + self::EXTREME_DAYS; $k++) {
                $high = max($high, $rows[$k]['high'] ?? $rows[$k]['close']);
                $low = min($low, $rows[$k]['low'] ?? $rows[$k]['close']);
            }
            $out['result_max20'] = $rate($high);
            $out['result_min20'] = $rate($low);
        }

        // トレーリング（売り D と同じ）：基準は買値と買った後の終値の最高値。終値がその (1 − 幅) 以下になった日に判断し、翌営業日の始値で売る。
        // データの終わりまで売れなければ、最後の終値で評価して未決済の印を付ける
        foreach (self::TRAILING as $p) {
            $peak = $buy;
            $line = 1 - $p / 100;
            $sold = null;
            for ($k = $b; $k < $n; $k++) {
                $c = $rows[$k]['close'];
                if ($c > $peak) {
                    $peak = $c;
                }
                if ($c <= $peak * $line) {
                    // 翌営業日以降で最初に始値のある日に売る
                    for ($s = $k + 1; $s < $n; $s++) {
                        if ($rows[$s]['open'] !== null) {
                            $sold = [$rate($rows[$s]['open']), $s - $b, 0];
                            break;
                        }
                    }
                    break;
                }
            }
            $sold ??= [$rate($rows[$n - 1]['close']), $n - 1 - $b, 1];
            [$out["result_tr{$p}_rate"], $out["result_tr{$p}_days"], $out["result_tr{$p}_open"]] = $sold;
        }

        return $out;
    }
}

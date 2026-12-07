<?php

namespace App\Domain\Backtest;

/**
 * 集計の道具（float）。検証用スクリプト（Python の statistics）と同じ答えになるよう、
 * 平均は誤差の出ない足し算（Python の math.fsum と同じ Shewchuk の方法）で出す
 */
final class Stats
{
    /** 誤差の出ない合計（math.fsum と同じ） */
    public static function fsum(array $values): float
    {
        $partials = [];
        foreach ($values as $x) {
            $i = 0;
            foreach ($partials as $y) {
                if (abs($x) < abs($y)) {
                    [$x, $y] = [$y, $x];
                }
                $hi = $x + $y;
                $lo = $y - ($hi - $x);
                if ($lo != 0.0) {
                    $partials[$i++] = $lo;
                }
                $x = $hi;
            }
            array_splice($partials, $i, count($partials) - $i, [$x]);
        }

        // 部分和を上から足す（math.fsum の最後の丸めと同じ）
        $n = count($partials);
        if ($n === 0) {
            return 0.0;
        }
        $hi = $partials[--$n];
        $lo = 0.0;
        while ($n > 0) {
            $x = $hi;
            $y = $partials[--$n];
            $hi = $x + $y;
            $yr = $hi - $x;
            $lo = $y - $yr;
            if ($lo != 0.0) {
                break;
            }
        }
        if ($n > 0 && (($lo < 0 && $partials[$n - 1] < 0) || ($lo > 0 && $partials[$n - 1] > 0))) {
            $y = $lo * 2;
            $x = $hi + $y;
            $yr = $x - $hi;
            if ($y == $yr) {
                $hi = $x;
            }
        }

        return $hi;
    }

    /** 平均（statistics.fmean と同じ） */
    public static function mean(array $values): float
    {
        return self::fsum($values) / count($values);
    }

    /** 中央値（statistics.median と同じ。偶数個なら真ん中 2 つの平均）。$sorted は小さい順 */
    public static function medianSorted(array $sorted): float
    {
        $n = count($sorted);
        $m = intdiv($n, 2);

        return $n % 2 === 1 ? $sorted[$m] : ($sorted[$m - 1] + $sorted[$m]) / 2;
    }

    /**
     * 件数・上位 1% を除いた平均・中央値。値がなければ null
     *
     * @param  list<float>  $values
     * @return array{n: int, trimmed: float, median: float}|null
     */
    public static function summary(array $values): ?array
    {
        $n = count($values);
        if ($n === 0) {
            return null;
        }
        sort($values);
        $cut = (int) floor($n * 0.01);
        $kept = $cut > 0 ? array_slice($values, 0, $n - $cut) : $values;

        return ['n' => $n, 'trimmed' => self::mean($kept), 'median' => self::medianSorted($values)];
    }
}

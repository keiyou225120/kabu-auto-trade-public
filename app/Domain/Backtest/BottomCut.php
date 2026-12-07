<?php

namespace App\Domain\Backtest;

/**
 * 下位○%を外す（docs/02、2026-11-19 第4弾）。物差しごとに、値がある銘柄を低い順に並べ（同じ値は銘柄コードの小さい順）、
 * 下から「値がある数 × 割合」（端数は切り捨て）を外す。どれか 1 つの物差しで入れば外す。値がない物差しでは外さない。
 * 上から外す物差し（値動きの大きさ 60 日。2026-11-27）は、同じ並びの上から同じ数を外す（同じ値なら銘柄コードの大きい方から）
 */
final class BottomCut
{
    /**
     * @param  array<string, array<string, float|null>>  $values  物差し => 銘柄コード => 値
     * @param  string  $pct  外す割合（%）
     * @param  list<string>  $fromTop  上から外す物差し
     * @return array<string, list<string>> 外す銘柄コード => 入った物差し
     */
    public static function excluded(array $values, string $pct, array $fromTop = []): array
    {
        $fraction = (float) $pct / 100;
        $out = [];
        foreach ($values as $factor => $byCode) {
            $rows = [];
            foreach ($byCode as $code => $v) {
                if ($v !== null) {
                    $rows[] = [$v, (string) $code];
                }
            }
            usort($rows, fn ($a, $b) => $a[0] <=> $b[0] ?: strcmp($a[1], $b[1]));
            $count = (int) floor(count($rows) * $fraction);
            $cut = in_array($factor, $fromTop, true) ? array_slice($rows, count($rows) - $count) : array_slice($rows, 0, $count);
            foreach ($cut as [, $code]) {
                $out[$code][] = $factor;
            }
        }

        return $out;
    }
}

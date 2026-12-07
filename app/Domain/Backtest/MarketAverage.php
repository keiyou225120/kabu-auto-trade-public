<?php

namespace App\Domain\Backtest;

use App\Domain\MarketData\Decimal;

/**
 * 市場平均の上昇率（等金額平均。docs/03 §4.1）。
 * 開始日に対象の銘柄を全銘柄同じ金額ずつ買い、終了日まで持った場合の上昇率 ＝ 各銘柄の上昇率の単純平均。
 * 価格の読み出しは呼び出し側（BacktestResultPresenter）で行い、ここは計算だけにする。
 */
final class MarketAverage
{
    /**
     * @param  iterable<array{start: string|int|float|null, end: string|int|float|null}>  $prices
     *   銘柄ごとの開始日の終値と、終了日（途中で上場廃止なら最後の日）の終値
     * @return array{rate: ?string, count: int} 上昇率（%）と、計算に使った銘柄数。使える銘柄がなければ rate は null
     */
    public static function equalWeightReturn(iterable $prices): array
    {
        $sum = '0';
        $count = 0;
        foreach ($prices as $price) {
            $start = Decimal::normalize($price['start'], Num::SCALE);
            $end = Decimal::normalize($price['end'], Num::SCALE);
            // 開始日に株価がない銘柄は入れない
            if ($start === null || $end === null || bccomp($start, '0', Num::SCALE) <= 0) {
                continue;
            }
            $sum = bcadd($sum, bcdiv(bcsub($end, $start, Num::SCALE), $start, Num::SCALE), Num::SCALE);
            $count++;
        }

        return [
            'rate' => $count === 0 ? null : bcdiv(bcmul($sum, '100', Num::SCALE), (string) $count, Num::SCALE),
            'count' => $count,
        ];
    }
}

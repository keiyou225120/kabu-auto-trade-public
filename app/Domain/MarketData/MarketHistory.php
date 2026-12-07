<?php

namespace App\Domain\MarketData;

/**
 * 銘柄の市場区分の履歴から、日ごとの区分を出す（2026-11-18、検証データの偏りを直す）。
 * その日より前に始まったいちばん新しい区間の区分を使う（区間のすき間や、一覧の最後の日のあとも同じ区分のまま）。
 * 履歴より前の日（取れる期間の 5 年より前）は、最初の区間の区分をさかのぼって使う
 */
final class MarketHistory
{
    /**
     * @param  list<array{market_code: string, start_date: string}>  $periods  その銘柄の区間（始まりの古い順）
     * @param  list<string>  $dates  日（古い順）
     * @return array<string, ?string> 日 => 区分。履歴がなければ null
     */
    public static function marketsOn(array $periods, array $dates): array
    {
        $out = [];
        $k = 0;
        foreach ($dates as $date) {
            while ($k + 1 < count($periods) && $periods[$k + 1]['start_date'] <= $date) {
                $k++;
            }
            $out[$date] = $periods[$k]['market_code'] ?? null;
        }

        return $out;
    }
}

<?php

namespace App\Domain\Trading;

/**
 * 相場の合図（docs/06 §9、もしもの時の決まり。2026-11-25 検証担当・利用者 OK）。DB を知らない計算だけ。売買は変えない
 *
 * - レベル 1：TOPIX の前日比が DROP_PCT 以下の日
 * - レベル 2（見直しの合図の 4 つ目）：直近 WINDOW_DAYS 営業日のうち BELOW_DAYS 日以上、TOPIX の終値が MA_DAYS 日線
 *   （その日までの直近 MA_DAYS 営業日の終値の単純平均）より下。線を越えた最初の日だけ
 */
final class MarketSignals
{
    /** 1 日の下げの線（%）。5 年で 17 日、年に 3〜7 日ほど（2026-11-25 TOPIX の確かめ） */
    public const DROP_PCT = -3.0;

    public const MA_DAYS = 200;

    /** レベル 2：直近 40 営業日のうち 30 日以上、200 日線より下 */
    public const WINDOW_DAYS = 40;

    public const BELOW_DAYS = 30;

    /** 前日比（%）。前日の値がなければ null */
    public static function change(?float $previous, float $close): ?float
    {
        return $previous === null || $previous <= 0 ? null : ($close / $previous - 1) * 100;
    }

    public static function isDrop(?float $changePct): bool
    {
        return $changePct !== null && $changePct <= self::DROP_PCT;
    }

    /**
     * 終値の並び（古い順）の最後の日の MA_DAYS 日線。日数が足りなければ null
     *
     * @param  list<float>  $closes
     */
    public static function movingAverage(array $closes): ?float
    {
        return count($closes) < self::MA_DAYS ? null : array_sum(array_slice($closes, -self::MA_DAYS)) / self::MA_DAYS;
    }

    /**
     * 終値の並び（古い順）の最後の日までの WINDOW_DAYS 営業日のうち、終値がその日の 200 日線より下だった日数。
     * 200 日線を出せない日が混じるなら null
     *
     * @param  list<float>  $closes
     */
    public static function daysBelow(array $closes): ?int
    {
        $n = count($closes);
        if ($n < self::MA_DAYS + self::WINDOW_DAYS - 1) {
            return null;
        }
        $below = 0;
        for ($i = $n - self::WINDOW_DAYS; $i < $n; $i++) {
            $ma = array_sum(array_slice($closes, $i - self::MA_DAYS + 1, self::MA_DAYS)) / self::MA_DAYS;
            $below += $closes[$i] < $ma ? 1 : 0;
        }

        return $below;
    }

    /** レベル 2 の線を越えた最初の日か（今日は BELOW_DAYS 日以上、前の日は未満） */
    public static function crossedLevel2(?int $today, ?int $yesterday): bool
    {
        return $today !== null && $today >= self::BELOW_DAYS && ($yesterday === null || $yesterday < self::BELOW_DAYS);
    }
}

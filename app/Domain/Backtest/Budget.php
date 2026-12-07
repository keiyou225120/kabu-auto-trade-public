<?php

namespace App\Domain\Backtest;

/**
 * 1 銘柄あたりの予算と株価上限の最大値（docs/02 §1、§3.5）。
 * 条件の入力チェック・画面表示・バックテストの株数計算で同じ式を使うため、ここに集める。
 */
final class Budget
{
    /** 1 銘柄あたりの予算 ＝ floor(運用金額 ÷ 目標保有銘柄数) */
    public static function perStock(int $capital, int $targetHoldings): int
    {
        return intdiv($capital, $targetHoldings);
    }

    /** 株価上限の最大値 ＝ floor(1 銘柄あたりの予算 ÷ 100)。この価格以下なら必ず 100 株以上買える */
    public static function maxPrice(int $capital, int $targetHoldings): int
    {
        return intdiv(self::perStock($capital, $targetHoldings), 100);
    }
}

<?php

namespace App\Domain\Backtest;

/**
 * バックテストの 10 進数計算（bcmath）の小さな補助。
 * 浮動小数点だと 12.34 が 12.3399… になり、切り捨て結果がずれるため、値はすべて数値文字列で扱う（docs/03 §5）。
 */
final class Num
{
    /** MA・上昇率・積和の計算に使う桁数 */
    public const SCALE = 10;

    /** 0 方向に切り捨てて小数第 $scale 位までにする（例：12.3456 → 12.34、−1.239 → −1.23） */
    public static function truncate(string $value, int $scale): string
    {
        // bcmath の加算は指定した桁数より下を 0 方向に切り捨てる
        return bcadd($value, '0', $scale);
    }

    /** 四捨五入（0 から遠い方へ）。表示・保存用の丸めに使う */
    public static function round(string $value, int $scale): string
    {
        $half = '0.'.str_repeat('0', $scale).'5';

        return str_starts_with($value, '-')
            ? bcsub($value, $half, $scale)
            : bcadd($value, $half, $scale);
    }

    public static function compare(string $a, string $b): int
    {
        return bccomp($a, $b, self::SCALE);
    }
}

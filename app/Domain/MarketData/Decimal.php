<?php

namespace App\Domain\MarketData;

/**
 * bcmath に渡せる数値文字列へ変換する小さな補助クラス
 *
 * DB や JSON から来る値は int / float / string が混ざるため、計算前に揃える。
 */
final class Decimal
{
    public static function normalize(int|float|string|null $value, int $scale = 10): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_float($value)) {
            // 1.0E-5 のような指数表記を避けるため固定小数点で文字列にする
            // （ここで丸めると後の切り捨てと二重になるため、十分な桁数で文字列化する）
            $value = sprintf('%.'.max($scale, 12).'F', $value);
        }

        $value = trim((string) $value);

        if (! is_numeric($value)) {
            throw new \InvalidArgumentException('数値ではありません: '.$value);
        }

        return bcadd($value, '0', $scale);
    }

    /** 2つの値が数値として等しいか（null 同士も等しいとみなす） */
    public static function equals(int|float|string|null $a, int|float|string|null $b, int $scale = 6): bool
    {
        $a = self::normalize($a, $scale);
        $b = self::normalize($b, $scale);

        if ($a === null || $b === null) {
            return $a === $b;
        }

        return bccomp($a, $b, $scale) === 0;
    }

    /** 差の絶対値が $tolerance 以下か */
    public static function near(int|float|string $a, int|float|string $b, string $tolerance, int $scale = 10): bool
    {
        $diff = bcsub(self::normalize($a, $scale), self::normalize($b, $scale), $scale);
        if (str_starts_with($diff, '-')) {
            $diff = substr($diff, 1);
        }

        return bccomp($diff, $tolerance, $scale) <= 0;
    }
}

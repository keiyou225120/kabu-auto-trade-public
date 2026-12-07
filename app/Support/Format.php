<?php

namespace App\Support;

use App\Domain\Backtest\Num;
use App\Domain\MarketData\Decimal;

/**
 * 画面表示用の書式（docs/04 §11：金額は 3 桁区切りの円、損益は符号と色を付ける）
 */
final class Format
{
    /** 金額。円未満を四捨五入する。$signed なら +/− を付ける（0 は符号なし） */
    public static function yen(int|float|string|null $value, bool $signed = false): string
    {
        if ($value === null) {
            return '-';
        }
        $rounded = Num::round(Decimal::normalize($value, 6), 0);
        $text = number_format(abs((int) $rounded)).' 円';
        if (! $signed || (int) $rounded === 0) {
            return ((int) $rounded < 0 ? '−' : '').$text;
        }

        return ((int) $rounded > 0 ? '+' : '−').$text;
    }

    /** 損益の色。プラスは赤、マイナスは青（日本の株価表示の慣習に合わせる） */
    public static function pnlClass(int|float|string|null $value): string
    {
        if ($value === null) {
            return 'text-slate-500';
        }
        $sign = bccomp(Num::round(Decimal::normalize($value, 6), 0), '0', 0);

        return match ($sign) {
            1 => 'text-red-600',
            -1 => 'text-blue-700',
            default => 'text-slate-700',
        };
    }

    /** 株価。調整後価格は小数になりうるので、小数があるときだけ小数第 2 位まで出す */
    public static function price(int|float|string|null $value): string
    {
        if ($value === null) {
            return '-';
        }
        $rounded = Num::round(Decimal::normalize($value, 6), 2);

        return number_format((float) $rounded, str_ends_with($rounded, '.00') ? 0 : 2);
    }

    /** 上昇率（%）。符号付き、小数第 3 位まで */
    public static function rate(string $value): string
    {
        $rounded = Num::round(Decimal::normalize($value, 6), 3);

        return (str_starts_with($rounded, '-') ? '−'.substr($rounded, 1) : '+'.$rounded).'%';
    }

    /** 割合（%）。符号付き、小数第 $scale 位まで。null は「—」 */
    public static function percent(?string $value, int $scale = 2): string
    {
        if ($value === null) {
            return '—';
        }
        $rounded = Num::round(Decimal::normalize($value, 10), $scale);

        return (str_starts_with($rounded, '-') ? '−'.substr($rounded, 1) : '+'.$rounded).'%';
    }

    public static function date(?string $date): string
    {
        return $date === null ? '-' : str_replace('-', '/', substr($date, 0, 10));
    }
}

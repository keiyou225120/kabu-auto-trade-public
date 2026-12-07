<?php

namespace App\Domain\Backtest;

/**
 * 売り F：利確・損切りの日中判定（docs/02 §4 F、03 §3.2）。
 * 実運用で指値（利確）と逆指値（損切り）を同時に出す OCO 注文を想定し、線に届いた日のうちに売れたことにする。
 *
 *   - 利確：高値 ≥ 買値 × (1 + X%) なら、その線の値段で売れた
 *   - 損切り：安値 ≤ 買値 × (1 − Y%) なら、その線の値段で売れた
 *   - 窓開け：始値の時点ですでに線を越えていたら、始値で売れた
 *   - 同じ日に両方届いたら、どちらが先かは日足では分からないので、損切りが先とみなす（厳しめ）
 */
final class BracketJudge
{
    public const STOP = 'stop';

    public const TAKE = 'take';

    /**
     * @param  string|null  $takeProfitPct  利確 X%（使わなければ null）
     * @param  string|null  $stopLossPct  損切り Y%（使わなければ null）
     */
    public function __construct(private readonly ?string $takeProfitPct, private readonly ?string $stopLossPct) {}

    /**
     * その日の値動きで売れたかを判定する。売れなければ null
     *
     * @return array{kind: string, price: string, line: string, gap: bool}|null
     */
    public function judge(string $buyPrice, ?string $open, ?string $high, ?string $low): ?array
    {
        if ($this->stopLossPct !== null && $low !== null) {
            $line = bcmul($buyPrice, bcsub('1', bcdiv($this->stopLossPct, '100', Num::SCALE), Num::SCALE), Num::SCALE);
            if (Num::compare($low, $line) <= 0) {
                $gap = $open !== null && Num::compare($open, $line) <= 0;

                return ['kind' => self::STOP, 'price' => $gap ? $open : $line, 'line' => $line, 'gap' => $gap];
            }
        }

        if ($this->takeProfitPct !== null && $high !== null) {
            $line = bcmul($buyPrice, bcadd('1', bcdiv($this->takeProfitPct, '100', Num::SCALE), Num::SCALE), Num::SCALE);
            if (Num::compare($high, $line) >= 0) {
                $gap = $open !== null && Num::compare($open, $line) >= 0;

                return ['kind' => self::TAKE, 'price' => $gap ? $open : $line, 'line' => $line, 'gap' => $gap];
            }
        }

        return null;
    }
}

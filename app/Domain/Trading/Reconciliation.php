<?php

namespace App\Domain\Trading;

/**
 * 帳簿と証券会社の持ち株の突き合わせ（docs/06 §6・V2 要件書「見張り」「例外」）。銘柄ごとの株数を比べ、合わない理由を見分ける。
 * 帳簿はすべての本番の運用の合計で見る（証券会社は口座の合計しか分からないため）。銘柄コードは 4 桁でそろえる
 */
final class Reconciliation
{
    /** 証券会社の株数が帳簿の整数倍（2 倍以上）：株式分割とみなす */
    public const SPLIT = 'split';

    /** 帳簿にあるのに証券会社にない：手で売ったとみなす */
    public const MANUAL_SOLD = 'manual_sold';

    /** 証券会社にあるのに帳簿にない：手で買ったもの（どの運用のものでもない） */
    public const NOT_IN_LEDGER = 'not_in_ledger';

    /** それ以外の株数の違い */
    public const QUANTITY = 'quantity';

    /**
     * @param  array<string, int>  $ledger  4 桁の銘柄コード => 帳簿の株数
     * @param  array<string, int>  $broker  4 桁の銘柄コード => 証券会社の株数
     * @return list<array{symbol: string, ledger: int, broker: int, kind: string, ratio?: int}> 合わなかった銘柄（合えば空）
     */
    public static function compare(array $ledger, array $broker): array
    {
        $out = [];
        $symbols = array_unique([...array_keys($ledger), ...array_keys($broker)]);
        sort($symbols);
        foreach ($symbols as $s) {
            $l = $ledger[$s] ?? 0;
            $b = $broker[$s] ?? 0;
            if ($l === $b) {
                continue;
            }
            $row = ['symbol' => (string) $s, 'ledger' => $l, 'broker' => $b];
            $out[] = match (true) {
                $l === 0 => $row + ['kind' => self::NOT_IN_LEDGER],
                $b === 0 => $row + ['kind' => self::MANUAL_SOLD],
                $b > $l && $b % $l === 0 => $row + ['kind' => self::SPLIT, 'ratio' => intdiv($b, $l)],
                default => $row + ['kind' => self::QUANTITY],
            };
        }

        return $out;
    }
}

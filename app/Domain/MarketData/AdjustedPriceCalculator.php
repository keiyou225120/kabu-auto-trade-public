<?php

namespace App\Domain\MarketData;

/**
 * 調整後価格の計算（docs/01 §3.1）
 *
 * 累積係数（ある日）＝ その日より後に起きた分割・併合の adj_factor をすべて掛けたもの。
 * 調整後価格 ＝ 調整前価格 × 累積係数、調整後出来高 ＝ 出来高 ÷ 累積係数。
 *
 * 例：6/10 に 1:2 分割（6/10 の adj_factor = 0.5）
 *   6/9 以前の累積係数は 0.5（1000円 → 500円）、6/10 以降は 1。
 *
 * 分割日当日の係数をその日自身に掛けるかどうかは J-Quants の実データで確認が必要なため、
 * $includeSameDay で切り替えられるようにしている（既定は「掛けない」）。
 */
final class AdjustedPriceCalculator
{
    public const FACTOR_SCALE = 12;

    public const PRICE_SCALE = 6;

    private const ONE = '1.000000000000';

    private const PRICE_FIELDS = ['open', 'high', 'low', 'close'];

    public function __construct(private readonly bool $includeSameDay = false) {}

    /**
     * 1銘柄分の日足をまとめて計算する。
     *
     * @param  array<int, array{date: string, adj_factor: string|float|int|null, open?: mixed, high?: mixed, low?: mixed, close?: mixed, volume?: mixed}>  $rows
     * @return array<int, array{date: string, cumulative_adj_factor: string, adj_open: ?string, adj_high: ?string, adj_low: ?string, adj_close: ?string, adj_volume: ?string}>
     *                                                                                                                                                                         入力と同じキー順で返す
     */
    public function calculate(array $rows): array
    {
        // 日付の新しい順に並べ、さかのぼりながら係数を掛けていく
        $order = array_keys($rows);
        usort($order, fn ($a, $b) => strcmp($rows[$b]['date'], $rows[$a]['date']));

        $results = [];
        $cumulative = self::ONE;

        foreach ($order as $key) {
            $row = $rows[$key];
            $factor = Decimal::normalize($row['adj_factor'] ?? 1, self::FACTOR_SCALE) ?? self::ONE;

            if ($this->includeSameDay) {
                $cumulative = bcmul($cumulative, $factor, self::FACTOR_SCALE);
                $results[$key] = $this->apply($row, $cumulative);
            } else {
                $results[$key] = $this->apply($row, $cumulative);
                $cumulative = bcmul($cumulative, $factor, self::FACTOR_SCALE);
            }
        }

        // 入力と同じ順に戻す
        $ordered = [];
        foreach (array_keys($rows) as $key) {
            $ordered[$key] = $results[$key];
        }

        return $ordered;
    }

    /**
     * ある日1日分の累積係数を、その銘柄の分割・併合イベント（adj_factor ≠ 1 の日）から求める。
     * 古い日付を後から取得したときなど、全期間を計算し直さずに済ませるために使う。
     *
     * @param  array<string, string|float|int>  $factorEvents  日付 => adj_factor
     */
    public function cumulativeFactorFor(string $date, array $factorEvents): string
    {
        $cumulative = self::ONE;

        foreach ($factorEvents as $eventDate => $factor) {
            $after = $this->includeSameDay ? strcmp($eventDate, $date) >= 0 : strcmp($eventDate, $date) > 0;
            if ($after) {
                $cumulative = bcmul($cumulative, Decimal::normalize($factor, self::FACTOR_SCALE), self::FACTOR_SCALE);
            }
        }

        return $cumulative;
    }

    /**
     * 累積係数を1日分の価格に適用する
     *
     * @return array{date: string, cumulative_adj_factor: string, adj_open: ?string, adj_high: ?string, adj_low: ?string, adj_close: ?string, adj_volume: ?string}
     */
    public function apply(array $row, string $cumulative): array
    {
        $result = [
            'date' => $row['date'],
            'cumulative_adj_factor' => $cumulative,
        ];

        foreach (self::PRICE_FIELDS as $field) {
            $value = Decimal::normalize($row[$field] ?? null);
            $result['adj_'.$field] = $value === null ? null : $this->round(bcmul($value, $cumulative, self::FACTOR_SCALE + 10));
        }

        $volume = Decimal::normalize($row['volume'] ?? null);
        $result['adj_volume'] = ($volume === null || bccomp($cumulative, '0', self::FACTOR_SCALE) === 0)
            ? null
            : $this->round(bcdiv($volume, $cumulative, self::FACTOR_SCALE + 10));

        return $result;
    }

    /** 小数第 PRICE_SCALE 位で四捨五入する（正の数のみを想定） */
    private function round(string $value): string
    {
        $half = '0.'.str_repeat('0', self::PRICE_SCALE).'5';
        $sign = bccomp($value, '0', self::FACTOR_SCALE + 10) < 0 ? '-' : '';

        return bcadd($value, $sign.$half, self::PRICE_SCALE);
    }
}

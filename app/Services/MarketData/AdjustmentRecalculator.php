<?php

namespace App\Services\MarketData;

use App\Domain\MarketData\AdjustedPriceCalculator;
use App\Domain\MarketData\Decimal;
use App\Models\DailyQuote;

/**
 * 1銘柄の全期間の累積係数・調整後価格を計算し直して保存する（API の再取得はしない）
 */
final class AdjustmentRecalculator
{
    private const ADJ_FIELDS = ['cumulative_adj_factor', 'adj_open', 'adj_high', 'adj_low', 'adj_close', 'adj_volume'];

    public function __construct(private readonly AdjustedPriceCalculator $calculator) {}

    /** @return int 値が変わった行数 */
    public function recalculate(string $code): int
    {
        $quotes = DailyQuote::where('code', $code)->orderBy('date')->get();

        $inputs = $quotes->map(fn (DailyQuote $q) => [
            'date' => $q->date,
            'adj_factor' => $q->adj_factor,
            'open' => $q->open,
            'high' => $q->high,
            'low' => $q->low,
            'close' => $q->close,
            'volume' => $q->volume,
        ])->all();

        $results = $this->calculator->calculate($inputs);
        $changed = 0;

        foreach ($quotes as $i => $quote) {
            $values = array_intersect_key($results[$i], array_flip(self::ADJ_FIELDS));

            $isSame = collect($values)->every(fn ($value, $field) => Decimal::equals($value, $quote->{$field}, 12));
            if ($isSame) {
                continue;
            }

            DailyQuote::whereKey($quote->id)->update($values + ['updated_at' => now()]);
            $changed++;
        }

        return $changed;
    }
}

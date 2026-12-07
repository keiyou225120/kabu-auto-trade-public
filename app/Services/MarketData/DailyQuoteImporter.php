<?php

namespace App\Services\MarketData;

use App\Domain\MarketData\AdjustedPriceCalculator;
use App\Domain\MarketData\Decimal;
use App\Models\DailyQuote;
use Illuminate\Support\Facades\DB;

/**
 * 1日分の日足を DB に保存する（1日分を1トランザクション）。
 *
 *  - 新しい行は登録、既存行で API の値が変わっていれば更新（updated に数える）、同じなら何もしない
 *  - 調整後価格は、その銘柄の分割・併合（adj_factor ≠ 1 の日）から累積係数を求めて計算する
 *  - adj_factor ≠ 1 の日が新しく入った（または変わった）銘柄は全期間を再計算する
 */
final class DailyQuoteImporter
{
    /** API の値として比較・保存する項目 */
    private const RAW_FIELDS = ['open', 'high', 'low', 'close', 'volume', 'turnover_value', 'adj_factor'];

    public function __construct(
        private readonly AdjustedPriceCalculator $calculator,
        private readonly AdjustmentRecalculator $recalculator,
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $rows  JQuantsClientInterface::dailyQuotes() の結果
     */
    public function import(string $date, array $rows): ImportResult
    {
        return DB::transaction(function () use ($date, $rows) {
            $existing = DailyQuote::where('date', $date)->get()->keyBy('code');
            $factorEvents = $this->loadFactorEvents();

            $now = now();
            $inserts = [];
            $updated = 0;
            $recalcCodes = [];

            // 同じ銘柄が重複して返ってきても1件として扱う
            $rowsByCode = collect($rows)->keyBy('code');

            foreach ($rowsByCode as $code => $row) {
                $raw = $this->normalizeRaw($row);
                $old = $existing->get($code);

                $isFactorEvent = bccomp($raw['adj_factor'], '1', AdjustedPriceCalculator::FACTOR_SCALE) !== 0;
                $factorChanged = $old === null
                    ? $isFactorEvent
                    : ! Decimal::equals($old->adj_factor, $raw['adj_factor'], AdjustedPriceCalculator::FACTOR_SCALE);

                if ($isFactorEvent) {
                    $factorEvents[$code][$date] = $raw['adj_factor'];
                } else {
                    unset($factorEvents[$code][$date]);
                }

                if ($factorChanged) {
                    $recalcCodes[$code] = true;
                }

                $cumulative = $this->calculator->cumulativeFactorFor($date, $factorEvents[$code] ?? []);
                $adjusted = $this->calculator->apply($raw + ['date' => $date], $cumulative);
                unset($adjusted['date']);

                if ($old === null) {
                    $inserts[] = ['code' => $code, 'date' => $date] + $raw + $adjusted + ['created_at' => $now, 'updated_at' => $now];

                    continue;
                }

                if ($this->sameRaw($old, $raw)) {
                    continue;
                }

                DailyQuote::whereKey($old->id)->update($raw + $adjusted + ['updated_at' => $now]);
                $updated++;
            }

            foreach (array_chunk($inserts, 500) as $chunk) {
                DailyQuote::insert($chunk);
            }

            foreach (array_keys($recalcCodes) as $code) {
                $this->recalculator->recalculate((string) $code);
            }

            return new ImportResult(
                fetchedCount: count($rows),
                insertedCount: count($inserts),
                updatedCount: $updated,
                recalculatedCodes: array_map('strval', array_keys($recalcCodes)),
            );
        });
    }

    /**
     * 分割・併合の日（adj_factor ≠ 1）を銘柄ごとに読み込む。件数は少ないので全件でよい
     *
     * @return array<string, array<string, string>> 銘柄コード => [日付 => adj_factor]
     */
    private function loadFactorEvents(): array
    {
        $events = [];

        DailyQuote::where('adj_factor', '!=', 1)
            ->get(['code', 'date', 'adj_factor'])
            ->each(function (DailyQuote $q) use (&$events) {
                $events[$q->code][$q->date] = Decimal::normalize($q->adj_factor, AdjustedPriceCalculator::FACTOR_SCALE);
            });

        return $events;
    }

    /** @return array<string, ?string> */
    private function normalizeRaw(array $row): array
    {
        $raw = [];
        foreach (self::RAW_FIELDS as $field) {
            $scale = $field === 'adj_factor' ? AdjustedPriceCalculator::FACTOR_SCALE : AdjustedPriceCalculator::PRICE_SCALE;
            $raw[$field] = Decimal::normalize($row[$field] ?? null, $scale);
        }
        $raw['adj_factor'] ??= '1';

        return $raw;
    }

    private function sameRaw(DailyQuote $old, array $raw): bool
    {
        foreach (self::RAW_FIELDS as $field) {
            if (! Decimal::equals($old->{$field}, $raw[$field], AdjustedPriceCalculator::PRICE_SCALE)) {
                return false;
            }
        }

        return true;
    }
}

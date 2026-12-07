<?php

namespace App\Services\MarketData;

use App\Domain\MarketData\CommonStockClassifier;
use App\Models\Stock;
use Carbon\CarbonImmutable;

/**
 * 銘柄一覧を stocks に upsert する（普通株の判定もここで行う）
 */
final class StockMasterUpdater
{
    public function __construct(private readonly CommonStockClassifier $classifier) {}

    /**
     * @param  array<int, array<string, mixed>>  $stocks  JQuantsClientInterface::listedStocks() の結果
     */
    public function update(array $stocks, CarbonImmutable $seenOn): int
    {
        $now = now();
        $rows = [];

        foreach ($stocks as $stock) {
            $rows[$stock['code']] = [
                'code' => $stock['code'],
                'name' => $stock['name'],
                'market_code' => $stock['market_code'],
                'market_name' => $stock['market_name'],
                'sector17_code' => $stock['sector17_code'],
                'sector33_code' => $stock['sector33_code'],
                'scale_category' => $stock['scale_category'],
                'is_common_stock' => $this->classifier->isCommonStock($stock['code'], $stock['market_code'], $stock['sector33_code']),
                'last_seen_on' => $seenOn->toDateString(),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        // 主キー（code）が同じなら更新、無ければ登録。created_at は更新しない
        foreach (array_chunk(array_values($rows), 500) as $chunk) {
            Stock::upsert($chunk, ['code'], [
                'name', 'market_code', 'market_name', 'sector17_code', 'sector33_code',
                'scale_category', 'is_common_stock', 'last_seen_on', 'updated_at',
            ]);
        }

        return count($rows);
    }
}

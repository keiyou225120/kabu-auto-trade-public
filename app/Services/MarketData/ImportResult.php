<?php

namespace App\Services\MarketData;

/**
 * 1日分の取り込み結果
 */
final class ImportResult
{
    public function __construct(
        public readonly int $fetchedCount,
        public readonly int $insertedCount,
        public readonly int $updatedCount,
        /** @var string[] 分割・併合で全期間を再計算した銘柄 */
        public readonly array $recalculatedCodes = [],
    ) {}
}

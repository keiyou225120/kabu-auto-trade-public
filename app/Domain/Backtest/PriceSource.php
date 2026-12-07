<?php

namespace App\Domain\Backtest;

/**
 * エンジンに日足を渡す窓口。DB から読む実装はフェーズ6、テストでは配列で作る。
 * エンジンは 1 日ずつ古い順に問い合わせるので、全期間を一度にメモリへ載せなくてよい。
 */
interface PriceSource
{
    /**
     * その日の調整後の始値・高値・安値・終値・出来高と、売買代金（調整しない値。任意）。データがない銘柄は含めない（値が null の項目はありうる）。
     * eligible（任意）が false の銘柄は、その日に対象の市場でなかったので買いのランキングに入れない（値段は持ち株の評価に使う）
     *
     * @return array<string, array{open: ?string, high: ?string, low: ?string, close: ?string, volume: ?string, turnover?: ?string, eligible?: bool}> 銘柄コード => 価格
     */
    public function quotesOn(string $date): array;
}

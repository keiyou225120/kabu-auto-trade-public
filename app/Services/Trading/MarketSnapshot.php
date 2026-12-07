<?php

namespace App\Services\Trading;

use App\Domain\MarketData\CommonStockClassifier;
use Illuminate\Support\Facades\DB;

/**
 * 自動運用の画面のグラフ・帳簿に出す市場平均（docs/06 §7）。DB は読むだけ。
 * 判断に使う並びの計算は 2026-11-24 に外した（判断はバックテストと同じ DayDecider で行う）
 */
final class MarketSnapshot
{
    public function __construct(private readonly string $market, private readonly float $priceMin, private readonly float $priceMax) {}

    /**
     * 市場平均の騰落率（%、日 => 値）：$from の終値が株価の範囲内の銘柄（プライム普通株）について、$from から各日までの騰落率の平均。
     *
     * @return array<string, float>
     */
    public function marketSeries(string $from, string $to): array
    {
        // その日にその市場だった銘柄（daily_metrics.market_code。再編より前は東証一部をプライム相当。2026-11-18）
        $markets = CommonStockClassifier::equivalents($this->market);
        $in = implode(',', array_fill(0, count($markets), '?'));
        $statement = DB::connection()->getPdo()->prepare("SELECT b.date, AVG(b.close / a.close - 1) * 100 FROM daily_metrics a
            JOIN stocks s ON s.code = a.code
            JOIN daily_metrics b ON b.code = a.code AND b.date BETWEEN ? AND ? AND b.close IS NOT NULL
            WHERE a.date = ? AND COALESCE(a.market_code, s.market_code) IN ({$in}) AND s.is_common_stock = 1 AND a.close >= ? AND a.close <= ?
            GROUP BY b.date ORDER BY b.date");
        $statement->execute([$from, $to, $from, ...$markets, $this->priceMin, $this->priceMax]);

        return array_map('floatval', $statement->fetchAll(\PDO::FETCH_KEY_PAIR));
    }

    /** 市場平均の $from から $to までの騰落率（%）。データがなければ null */
    public function marketReturn(string $from, string $to): ?float
    {
        return $this->marketSeries($from, $to)[$to] ?? null;
    }
}

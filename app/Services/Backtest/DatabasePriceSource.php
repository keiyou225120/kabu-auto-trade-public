<?php

namespace App\Services\Backtest;

use App\Domain\Backtest\PriceSource;
use App\Domain\MarketData\Decimal;
use Illuminate\Support\Facades\DB;

/**
 * DB の日足（調整後の始値・高値・安値・終値・出来高と、売買代金）をエンジンに 1 日ずつ渡す
 */
final class DatabasePriceSource implements PriceSource
{
    /** @var array<string, true> */
    private readonly array $codes;

    /**
     * @param  list<string>  $codes  読み込む銘柄（スクリーニングの母集団）
     * @param  list<string>|null  $markets  その日にこの市場区分だった銘柄だけを買いの候補にする（daily_metrics.market_code。2026-11-18）。
     *   null なら絞らない（銘柄セット）。$alwaysEligible の銘柄（「その他」市場の ETF など）は区分を見ない
     * @param  list<string>  $alwaysEligible
     */
    public function __construct(array $codes, private readonly ?array $markets = null, array $alwaysEligible = [])
    {
        $this->codes = array_fill_keys($codes, true);
        // 区分の履歴がない銘柄は今の区分で数える（事前計算の値がない日にも効くよう、ここで決めておく）
        $noHistory = $markets === null ? [] : DB::table('stocks')->whereIn('market_code', $markets)
            ->whereNotIn('code', fn ($q) => $q->select('code')->from('stock_market_periods'))->pluck('code')->all();
        $this->alwaysEligible = array_fill_keys([...$alwaysEligible, ...$noHistory], true);
    }

    /** @var array<string, true> */
    private readonly array $alwaysEligible;

    public function quotesOn(string $date): array
    {
        // 1 日分を 1 回の問い合わせで読み、母集団以外は PHP 側で捨てる（銘柄数が多く IN 句より速い）
        $quotes = [];
        $eligible = $this->markets === null ? null
            : DB::table('daily_metrics')->where('date', $date)->whereIn('market_code', $this->markets)->pluck('code')->flip()->all() + $this->alwaysEligible;
        foreach (DB::table('daily_quotes')->where('date', $date)->get(['code', 'adj_open', 'adj_high', 'adj_low', 'adj_close', 'adj_volume', 'turnover_value', 'close']) as $row) {
            if (! isset($this->codes[$row->code])) {
                continue;
            }
            // SQLite は小数を浮動小数点で返すことがあるので、計算前に 10 進数の文字列にそろえる
            $quotes[$row->code] = [
                'open' => Decimal::normalize($row->adj_open, 6),
                'high' => Decimal::normalize($row->adj_high, 6),
                'low' => Decimal::normalize($row->adj_low, 6),
                'close' => Decimal::normalize($row->adj_close, 6),
                'volume' => Decimal::normalize($row->adj_volume, 6),
                // 売買代金は分割の調整をしない値（J-Quants の Va。並べ方「売買代金」で使う）
                'turnover' => Decimal::normalize($row->turnover_value, 6),
                // 調整前の終値（その日に実際に買う値段。株価の範囲を先に当てる条件で使う。2026-11-19）
                'raw_close' => Decimal::normalize($row->close, 6),
            ] + ($eligible === null ? [] : ['eligible' => isset($eligible[$row->code])]);
        }

        return $quotes;
    }
}

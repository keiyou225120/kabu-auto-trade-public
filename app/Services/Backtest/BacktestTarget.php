<?php

namespace App\Services\Backtest;

use App\Domain\MarketData\CommonStockClassifier;
use App\Models\BacktestRun;
use App\Models\SimulationCondition;
use App\Models\Stock;
use App\Models\StockSet;

/**
 * バックテストの対象（docs/03 §13）：市場（複数可）か銘柄セット。実行するときに選び、結果（backtest_runs.target）に写して残す。
 * 対象の銘柄コードを決めるのはここだけにして、実行・CSV 出力・日ごとの表がみな同じ銘柄を使うようにする
 */
final class BacktestTarget
{
    public const TYPE_MARKETS = 'markets';

    public const TYPE_SET = 'set';

    /** @param  list<string>  $markets  市場コード（画面の並び順にそろえる） */
    public static function markets(array $markets): array
    {
        return ['type' => self::TYPE_MARKETS, 'markets' => array_values(array_intersect(array_keys(SimulationCondition::MARKETS), $markets))];
    }

    /** 銘柄セット。あとでセットを消しても結果だけで対象が分かり、表や CSV を作り直せるよう、銘柄コードも写す */
    public static function set(StockSet $set): array
    {
        return ['type' => self::TYPE_SET, 'set_id' => $set->id, 'set_name' => $set->name, 'codes' => $set->codes()];
    }

    /** 一覧に出す文字（例：プライム・スタンダード、セット：日経・TOPIX連動（6）） */
    public static function label(array $target): string
    {
        if ($target['type'] === self::TYPE_SET) {
            return 'セット：'.$target['set_name'].'（'.number_format(count($target['codes'])).'）';
        }

        return implode('・', array_map(fn ($m) => SimulationCondition::MARKETS[$m] ?? $m, $target['markets']));
    }

    /**
     * 対象の銘柄コード。市場なら、3 市場は普通株だけ・「その他」はすべて（Stock::universe）。セットなら写した銘柄そのまま
     *
     * @return list<string>
     */
    public static function codes(array $target): array
    {
        if ($target['type'] === self::TYPE_SET) {
            return $target['codes'];
        }

        // 市場：一度でもその市場だった普通株（上場廃止した銘柄も入る。日ごとに買いの候補にするかは eligibleMarkets で見る。2026-11-18）と、「その他」市場の銘柄
        $markets = self::stockMarkets($target);
        // 区分の履歴がない銘柄は、今の区分で数える
        $codes = $markets === [] ? [] : Stock::where('is_common_stock', true)->where(fn ($w) => $w
            ->whereIn('code', fn ($q) => $q->select('code')->from('stock_market_periods')->whereIn('market_code', $markets))
            ->orWhere(fn ($q) => $q->whereIn('market_code', $markets)->whereNotIn('code', fn ($q2) => $q2->select('code')->from('stock_market_periods'))))
            ->pluck('code')->all();

        return array_values(array_unique([...$codes, ...self::otherCodes($target)]));
    }

    /**
     * その日に対象だったかを見る市場区分（daily_metrics.market_code。再編より前は東証一部をプライム相当）。銘柄セットは null（絞らない）
     *
     * @return list<string>|null
     */
    public static function eligibleMarkets(array $target): ?array
    {
        return $target['type'] === self::TYPE_SET ? null : self::stockMarkets($target);
    }

    /** 「その他」市場（ETF など）の銘柄。区分の履歴は見ず、いつでも対象 */
    public static function otherCodes(array $target): array
    {
        return $target['type'] === self::TYPE_MARKETS && in_array(SimulationCondition::OTHER_MARKET, $target['markets'], true)
            ? Stock::where('market_code', SimulationCondition::OTHER_MARKET)->pluck('code')->all() : [];
    }

    /** @return list<string> */
    private static function stockMarkets(array $target): array
    {
        $codes = [];
        foreach (array_diff($target['markets'], [SimulationCondition::OTHER_MARKET]) as $m) {
            array_push($codes, ...CommonStockClassifier::equivalents($m));
        }

        return array_values(array_unique($codes));
    }

    /** 結果の対象。対象の列を足す前の結果（念のため）は、条件の写しの対象市場 */
    public static function ofRun(BacktestRun $run): array
    {
        return $run->target ?? self::markets($run->condition_snapshot['target_markets'] ?? SimulationCondition::DEFAULT_MARKETS);
    }
}

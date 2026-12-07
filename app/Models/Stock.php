<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * 銘柄情報
 */
class Stock extends Model
{
    protected $primaryKey = 'code';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    /** 東証 33 業種（業種コード => 名前）。銘柄セットの登録画面の表示・絞り込みに使う。9999 は ETF・REIT など */
    public const SECTOR33 = [
        '0050' => '水産・農林業', '1050' => '鉱業', '2050' => '建設業', '3050' => '食料品', '3100' => '繊維製品',
        '3150' => 'パルプ・紙', '3200' => '化学', '3250' => '医薬品', '3300' => '石油・石炭製品', '3350' => 'ゴム製品',
        '3400' => 'ガラス・土石製品', '3450' => '鉄鋼', '3500' => '非鉄金属', '3550' => '金属製品', '3600' => '機械',
        '3650' => '電気機器', '3700' => '輸送用機器', '3750' => '精密機器', '3800' => 'その他製品', '4050' => '電気・ガス業',
        '5050' => '陸運業', '5100' => '海運業', '5150' => '空運業', '5200' => '倉庫・運輸関連業', '5250' => '情報・通信業',
        '6050' => '卸売業', '6100' => '小売業', '7050' => '銀行業', '7100' => '証券、商品先物取引業', '7150' => '保険業',
        '7200' => 'その他金融業', '8050' => '不動産業', '9050' => 'サービス業', '9999' => 'その他',
    ];

    /**
     * バックテストの対象銘柄（docs/02 §3.3）：選んだ市場のうち、プライム・スタンダード・グロースは普通株だけ、
     * 「その他（ETF など）」はその市場の銘柄すべて。実行とCSV 出力の両方でこの絞り込みを使う
     *
     * @param  list<string>  $markets  条件の対象市場（市場コード）
     */
    public function scopeUniverse(Builder $query, array $markets): void
    {
        $stockMarkets = array_values(array_diff($markets, [SimulationCondition::OTHER_MARKET]));
        $withOther = in_array(SimulationCondition::OTHER_MARKET, $markets, true);

        $query->where(function (Builder $w) use ($stockMarkets, $withOther) {
            $w->where(fn (Builder $q) => $q->where('is_common_stock', true)->whereIn('market_code', $stockMarkets));
            if ($withOther) {
                $w->orWhere('market_code', SimulationCondition::OTHER_MARKET);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'is_common_stock' => 'boolean',
        ];
    }
}

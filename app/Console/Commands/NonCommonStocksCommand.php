<?php

namespace App\Console\Commands;

use App\Models\Stock;
use Illuminate\Console\Command;

/**
 * 普通株ではないと判定された銘柄の一覧（判定ルールの確認用）
 */
class NonCommonStocksCommand extends Command
{
    protected $signature = 'jquants:non-common-stocks {--market= : 市場名で絞り込む（例：プライム）}';

    protected $description = '普通株ではないと判定された銘柄を一覧表示する';

    public function handle(): int
    {
        $query = Stock::where('is_common_stock', false)->orderBy('code');
        if ($market = $this->option('market')) {
            $query->where('market_name', $market);
        }

        $stocks = $query->get(['code', 'name', 'market_name', 'sector33_code']);
        $this->table(['コード', '銘柄名', '市場', '33業種'], $stocks->map->only(['code', 'name', 'market_name', 'sector33_code'])->all());
        $this->line('合計 '.$stocks->count().' 件（普通株 '.Stock::where('is_common_stock', true)->count().' 件）');

        return self::SUCCESS;
    }
}

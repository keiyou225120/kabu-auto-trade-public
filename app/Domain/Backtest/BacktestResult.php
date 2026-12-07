<?php

namespace App\Domain\Backtest;

/**
 * バックテストの結果（docs/03 §4、§6）。金額は小数を含む数値文字列（表示のときに円未満を四捨五入する）
 */
final class BacktestResult
{
    /**
     * @param  list<array<string, mixed>>  $trades  売買イベント（発生順）。index が取引の番号
     * @param  list<array<string, mixed>>  $daily  日ごとの損益
     * @param  list<array<string, mixed>>  $holdings  終了時点の保有
     * @param  array<string, mixed>  $summary  集計値
     */
    public function __construct(
        public readonly array $trades,
        public readonly array $daily,
        public readonly array $holdings,
        public readonly array $summary,
    ) {}
}

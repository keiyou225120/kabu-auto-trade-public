<?php

/**
 * 型1（損小利大型）ゴールデンクロス 180 通り（2026-11-01 依頼）。
 * MA_A × MA_B × クロスからの日数 D × トレーリング幅 T の全組み合わせ（3 × 4 × 3 × 5）。
 *
 * - conditions[].input：条件の入力（画面から送るのと同じ形。SimulationConditionSeeder が入力チェックを通して登録する）
 * - columns と conditions[].params：結果 CSV（backtest:results-csv）の「組み合わせ」の列の見出しと値。記録表の列にそろえる
 */
$conditions = [];
foreach ([5, 8, 10] as $a) {
    foreach ([15, 20, 25, 30] as $b) {
        foreach ([1, 5, 10] as $days) {
            foreach ([5, 8, 10, 15, 20] as $trailing) {
                $conditions[] = [
                    'input' => [
                        'name' => sprintf('T1GC-A%02d-B%02d-D%02d-T%02d', $a, $b, $days, $trailing),
                        'capital' => 10_000_000,
                        'target_holdings' => 10,
                        'buy_timing' => 'open',
                        'sell_timing' => 'open',
                        'memo' => '型1 ゴールデンクロス 180通り（2026-11-01）',
                        // 上昇率の条件は実質効かせない（−100% より下がる MA はない）。点数は出来高倍率なので係数は 0
                        'buy_mas' => [
                            ['period' => $a, 'min_rate' => '-100', 'weight' => '0'],
                            ['period' => $b, 'min_rate' => '-100', 'weight' => '0'],
                        ],
                        'buy_relations' => [],
                        'buy_crosses' => [['x' => $a, 'y' => $b, 'days' => $days]],
                        'buy_breakout_enabled' => false,
                        'buy_volume_enabled' => true,
                        'buy_volume_period' => 20,
                        'buy_volume_min_ratio' => null, // 最低倍率なし（点数だけに使う）
                        'score_source' => 'volume_ratio',
                        'price_max' => 10_000,
                        'price_min' => null,
                        'sell_rank_enabled' => false,
                        'sell_ma_change_enabled' => false,
                        'sell_cross_enabled' => false,
                        'sell_trailing_enabled' => true,
                        'sell_trailing_pct' => (string) $trailing,
                        'sell_time_enabled' => false,
                        'sell_bracket_enabled' => false,
                    ],
                    'params' => ["MA{$a}", "MA{$b}", $days, $trailing],
                ];
            }
        }
    }
}

return [
    'prefix' => 'T1GC',
    'columns' => ['MA_A', 'MA_B', 'クロスから日数', 'トレーリング率(%)'],
    'conditions' => $conditions,
];

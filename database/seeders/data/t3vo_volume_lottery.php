<?php

/**
 * 型3 くじ引き比較 10 回（2026-11-05 依頼）。T3BS-P10（素直な型3）と同じで、点数の元だけ出来高倍率（くじ引きの見本）に替える。
 * 「MA75 が上向きならどれを選んでも良かった」の可能性を確かめるため。売り 5 種 × 期間（前半 H1・後半 H2）。
 */
$halves = ['H1' => '前半', 'H2' => '後半'];
$sells = ['R1' => ['rank' => 10], 'R2' => ['rank' => 20], 'TR03' => ['trailing' => 3], 'TR05' => ['trailing' => 5], 'TR10' => ['trailing' => 10]];

$conditions = [];
foreach ($sells as $sellKey => $sell) {
    foreach ($halves as $half => $halfLabel) {
        $rankN = $sell['rank'] ?? null;
        $trailing = $sell['trailing'] ?? null;
        $conditions[] = [
            'input' => [
                'name' => "T3VO-P10-{$sellKey}-{$half}",
                'capital' => 10_000_000,
                'target_holdings' => 10,
                'buy_timing' => 'open',
                'sell_timing' => 'open',
                'memo' => "型3 くじ引き比較 10回（2026-11-05）{$halfLabel}用",
                // MA75 は足切りだけに使う（係数 0）。順位は出来高倍率で付ける
                'buy_mas' => [['period' => 75, 'min_rate' => '0', 'weight' => '0']],
                'buy_relations' => [['a' => 'price', 'b' => 75]],
                'buy_crosses' => [],
                'buy_breakout_enabled' => false,
                'buy_volume_enabled' => true,
                'buy_volume_period' => 20,
                'buy_volume_min_ratio' => null,
                'score_source' => 'volume_ratio',
                'price_max' => 10_000,
                'price_min' => null,
                'sell_rank_enabled' => $rankN !== null,
                'sell_rank_n' => $rankN,
                'sell_ma_change_enabled' => false,
                'sell_cross_enabled' => false,
                'sell_trailing_enabled' => $trailing !== null,
                'sell_trailing_pct' => $trailing !== null ? (string) $trailing : null,
                'sell_time_enabled' => false,
                'sell_bracket_enabled' => false,
            ],
            'params' => [10, '出来高倍率', $rankN !== null ? '順位' : 'トレーリング', $rankN, $trailing, $halfLabel],
        ];
    }
}

return [
    'prefix' => 'T3VO',
    'columns' => ['保有数', '点数の元', '売り方', '許容順位', 'トレーリング率(%)', '期間'],
    'conditions' => $conditions,
];

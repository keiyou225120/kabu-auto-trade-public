<?php

/**
 * 型3（分散ローテ型）の物差し 30 回（2026-11-04 依頼。保有 10 の 10 回のあと、保有 3・5 の 20 回を追加）。
 * 足切りは MA75 の上昇率 ≧ 0% と 株価 ＞ MA75 だけ。保有数 × 売り 5 種 × 期間（前半 H1・後半 H2）。
 * 厳しい足切りが効いているのか、MA75 の順位だけで十分なのかを分けるため。
 */
$halves = ['H1' => '前半', 'H2' => '後半'];
// 売り：順位（許容順位 ＝ 保有数 × 倍率）、またはトレーリング率
$sells = ['R1' => ['rank' => 1], 'R2' => ['rank' => 2], 'TR03' => ['trailing' => 3], 'TR05' => ['trailing' => 5], 'TR10' => ['trailing' => 10]];

$conditions = [];
foreach ([3, 5, 10] as $holdings) {
    foreach ($sells as $sellKey => $sell) {
        foreach ($halves as $half => $halfLabel) {
            $rankN = isset($sell['rank']) ? $holdings * $sell['rank'] : null;
            $trailing = $sell['trailing'] ?? null;
            $conditions[] = [
                'input' => [
                    'name' => sprintf('T3BS-P%02d-%s-%s', $holdings, $sellKey, $half),
                    'capital' => 1_000_000 * $holdings,
                    'target_holdings' => $holdings,
                    'buy_timing' => 'open',
                    'sell_timing' => 'open',
                    'memo' => $holdings === 10 ? "型3 物差し 10回（2026-11-04）{$halfLabel}用" : "型3 物差し 保有3・5 の追加20回（2026-11-04）{$halfLabel}用",
                    'buy_mas' => [['period' => 75, 'min_rate' => '0', 'weight' => '1']],
                    'buy_relations' => [['a' => 'price', 'b' => 75]],
                    'buy_crosses' => [],
                    'buy_breakout_enabled' => false,
                    'buy_volume_enabled' => false,
                    'score_source' => 'ma_rate',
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
                'params' => [$holdings, $rankN !== null ? '順位' : 'トレーリング', $rankN, $trailing, $halfLabel],
            ];
        }
    }
}

return [
    'prefix' => 'T3BS',
    'columns' => ['保有数', '売り方', '許容順位', 'トレーリング率(%)', '期間'],
    'conditions' => $conditions,
];

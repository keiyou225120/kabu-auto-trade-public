<?php

/**
 * 検証第2弾 第5回：候補 A のバックテスト 36 回（2026-11-08 依頼）。DB 集計（第4回）とのずれ（枠・順位・買い直しなし）を見る。
 * 段階（S1・S2・A）× 保有数（10・30・100）× 売り（トレーリング 10% だけ／時間切れ 20 日だけ）× 期間（前半 H1・後半 H2）。
 * 対象はバックテスト実行時に --markets=0111（プライム）。資金は 1 銘柄 100 万円になるよう保有数 × 100 万円。
 * S1 は株価の絞り込みなしだが、株価上限は 1 銘柄の予算 ÷ 100（10,000 円）より上にできないので 10,000 円にする。
 */
$stages = [
    'S1' => ['label' => 'S1 MA20', 'price_min' => null, 'price_max' => 10_000, 'volatility' => null],
    'S2' => ['label' => 'S2 MA20×株価帯', 'price_min' => 500, 'price_max' => 2_999, 'volatility' => null],
    'A' => ['label' => 'A 候補', 'price_min' => 500, 'price_max' => 2_999, 'volatility' => ['period' => 20, 'min' => '1.2859', 'max' => '2.2211']],
];
$sells = ['TR10' => 'トレーリング10%', 'TE20' => '時間切れ20日'];
$halves = ['H1' => '前半', 'H2' => '後半'];

$conditions = [];
foreach ($stages as $stageKey => $stage) {
    foreach ([10, 30, 100] as $holdings) {
        foreach ($sells as $sellKey => $sellLabel) {
            foreach ($halves as $half => $halfLabel) {
                $conditions[] = [
                    'input' => [
                        'name' => sprintf('T2A-%s-P%03d-%s-%s', $stageKey, $holdings, $sellKey, $half),
                        'capital' => 1_000_000 * $holdings,
                        'target_holdings' => $holdings,
                        'buy_timing' => 'open',
                        'sell_timing' => 'open',
                        'memo' => "検証第2弾 第5回 候補Aのバックテスト（2026-11-08）{$halfLabel}用",
                        // MA20 の上昇率 0.1 以上 1.4 未満。点数も MA20 の上昇率（係数 1）
                        'buy_mas' => [['period' => 20, 'min_rate' => '0.1', 'max_rate' => '1.4', 'weight' => '1']],
                        'buy_relations' => [],
                        'buy_crosses' => [],
                        'buy_breakout_enabled' => false,
                        'buy_volume_enabled' => false,
                        'buy_volatility_enabled' => $stage['volatility'] !== null,
                        'buy_volatility_period' => $stage['volatility']['period'] ?? null,
                        'buy_volatility_min' => $stage['volatility']['min'] ?? null,
                        'buy_volatility_max' => $stage['volatility']['max'] ?? null,
                        'score_source' => 'ma_rate',
                        'price_max' => $stage['price_max'],
                        'price_min' => $stage['price_min'],
                        'sell_rank_enabled' => false,
                        'sell_ma_change_enabled' => false,
                        'sell_cross_enabled' => false,
                        'sell_trailing_enabled' => $sellKey === 'TR10',
                        'sell_trailing_pct' => $sellKey === 'TR10' ? '10' : null,
                        'sell_time_enabled' => $sellKey === 'TE20',
                        'sell_time_days' => $sellKey === 'TE20' ? 20 : null,
                        'sell_bracket_enabled' => false,
                    ],
                    'params' => [$stage['label'], $holdings, $sellLabel, $halfLabel],
                ];
            }
        }
    }
}

return [
    'prefix' => 'T2A',
    'columns' => ['段階', '保有数', '売り', '期間'],
    'conditions' => $conditions,
];

<?php

/**
 * 検証第2弾 第8回：MA20 上昇率の帯を狭めた候補 A のバックテスト 24 回（2026-11-08 依頼）。第5回（t2a_candidate_a.php）と同じ作り。
 * 帯（A1・A2・A3）× 保有数（10・30）× 売り（トレーリング 10% だけ／時間切れ 20 日だけ）× 期間（前半 H1・後半 H2）。
 * 共通：株価 500〜2,999 円、値動きの大きさ 20 日 1.2859〜2.2211、点数は MA20 の上昇率。実行時に --markets=0111。資金は保有数 × 100 万円。
 */
$volatility = ['period' => 20, 'min' => '1.2859', 'max' => '2.2211'];
$stages = [
    'A1' => ['label' => 'A1（0.3〜0.7）', 'rate' => ['0.3', '0.7'], 'price_min' => 500, 'price_max' => 2_999, 'volatility' => $volatility],
    'A2' => ['label' => 'A2（0.3〜0.6）', 'rate' => ['0.3', '0.6'], 'price_min' => 500, 'price_max' => 2_999, 'volatility' => $volatility],
    'A3' => ['label' => 'A3（0.2〜0.8）', 'rate' => ['0.2', '0.8'], 'price_min' => 500, 'price_max' => 2_999, 'volatility' => $volatility],
];
$sells = ['TR10' => 'トレーリング10%', 'TE20' => '時間切れ20日'];
$halves = ['H1' => '前半', 'H2' => '後半'];

$conditions = [];
foreach ($stages as $stageKey => $stage) {
    foreach ([10, 30] as $holdings) {
        foreach ($sells as $sellKey => $sellLabel) {
            foreach ($halves as $half => $halfLabel) {
                $conditions[] = [
                    'input' => [
                        'name' => sprintf('T2B-%s-P%03d-%s-%s', $stageKey, $holdings, $sellKey, $half),
                        'capital' => 1_000_000 * $holdings,
                        'target_holdings' => $holdings,
                        'buy_timing' => 'open',
                        'sell_timing' => 'open',
                        'memo' => "検証第2弾 第8回 帯を狭めた候補Aのバックテスト（2026-11-08）{$halfLabel}用",
                        // MA20 の上昇率の帯（下限以上・上限未満）。点数も MA20 の上昇率（係数 1）
                        'buy_mas' => [['period' => 20, 'min_rate' => $stage['rate'][0], 'max_rate' => $stage['rate'][1], 'weight' => '1']],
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
    'prefix' => 'T2B',
    'columns' => ['段階', '保有数', '売り', '期間'],
    'conditions' => $conditions,
];

<?php

/**
 * 検証第2弾 第11回：無作為 5 組の銘柄セットごとのバックテスト 30 回（2026-11-09 依頼）。
 * 銘柄セット「第2弾_無作為組1〜5」（第4回の組分け、種 20261108）を、実行時に --set=ID で選ぶ。結果 CSV で組ごとに別の行にするため、条件は組ごとに分ける。
 * 本命（MA75）：第10回と同じ A2 の足切り＋点数は MA75 の上昇率（MA20 係数 0）。5 組 × トレーリング 10%／時間切れ 20 日 × 前半・後半 ＝ 20 回。
 * 比べる相手（MA20）：第8回の A2（点数は MA20 の上昇率）。5 組 × トレーリング 10% × 前半・後半 ＝ 10 回。
 * 共通：保有 10、資金 1,000 万円、株価 500〜2,999 円、値動き 20 日 1.2859〜2.2211。
 */
$orders = [
    'MA75' => ['label' => 'MA75の高い順（本命）', 'sells' => ['TR10', 'TE20'],
        'mas' => [['period' => 20, 'min_rate' => '0.3', 'max_rate' => '0.6', 'weight' => '0'], ['period' => 75, 'min_rate' => '-100', 'weight' => '1']]],
    'MA20' => ['label' => 'MA20の高い順（第8回 A2）', 'sells' => ['TR10'],
        'mas' => [['period' => 20, 'min_rate' => '0.3', 'max_rate' => '0.6', 'weight' => '1']]],
];
$sellLabels = ['TR10' => 'トレーリング10%', 'TE20' => '時間切れ20日'];
$halves = ['H1' => '前半', 'H2' => '後半'];

$conditions = [];
foreach (range(1, 5) as $group) {
    foreach ($orders as $orderKey => $order) {
        foreach ($order['sells'] as $sellKey) {
            foreach ($halves as $half => $halfLabel) {
                $conditions[] = [
                    'input' => [
                        'name' => sprintf('T2D-G%d-%s-P010-%s-%s', $group, $orderKey, $sellKey, $half),
                        'capital' => 10_000_000,
                        'target_holdings' => 10,
                        'buy_timing' => 'open',
                        'sell_timing' => 'open',
                        'memo' => "検証第2弾 第11回 無作為組{$group}用（2026-11-09）{$halfLabel}。実行時に銘柄セット「第2弾_無作為組{$group}」を選ぶ",
                        'buy_mas' => $order['mas'],
                        'buy_relations' => [],
                        'buy_crosses' => [],
                        'buy_breakout_enabled' => false,
                        'buy_volume_enabled' => false,
                        'buy_volatility_enabled' => true,
                        'buy_volatility_period' => 20,
                        'buy_volatility_min' => '1.2859',
                        'buy_volatility_max' => '2.2211',
                        'score_source' => 'ma_rate',
                        'price_max' => 2_999,
                        'price_min' => 500,
                        'sell_rank_enabled' => false,
                        'sell_ma_change_enabled' => false,
                        'sell_cross_enabled' => false,
                        'sell_trailing_enabled' => $sellKey === 'TR10',
                        'sell_trailing_pct' => $sellKey === 'TR10' ? '10' : null,
                        'sell_time_enabled' => $sellKey === 'TE20',
                        'sell_time_days' => $sellKey === 'TE20' ? 20 : null,
                        'sell_bracket_enabled' => false,
                    ],
                    'params' => ["組{$group}", $order['label'], $sellLabels[$sellKey], $halfLabel],
                ];
            }
        }
    }
}

return [
    'prefix' => 'T2D',
    'columns' => ['組', '並べ方', '売り', '期間'],
    'conditions' => $conditions,
];

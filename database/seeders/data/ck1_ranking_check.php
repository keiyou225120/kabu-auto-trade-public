<?php

/**
 * アプリ改修 A〜E の DB との突き合わせ（2026-11-11、要件書「4. 確かめ方」）。
 * 手順が出すルールを、新しい並べ方・下限なしの帯で表したもの。実行時に --markets=0111、期間 2025-12-01〜2025-12-31。
 * 運用 300 万円・保有 10・株価 200〜3,000 円・売りはトレーリング 10%。
 */
$rule = fn (string $name, string $memo, array $buyMas, string $source, ?int $period, string $order, array $params) => [
    'input' => [
        'name' => $name,
        'capital' => 3_000_000,
        'target_holdings' => 10,
        'buy_timing' => 'open',
        'sell_timing' => 'open',
        'memo' => $memo,
        'buy_mas' => $buyMas,
        'buy_relations' => [],
        'buy_crosses' => [],
        'buy_breakout_enabled' => false,
        'buy_volume_enabled' => false,
        'buy_volatility_enabled' => false,
        'score_source' => $source,
        'score_period' => $period,
        'score_order' => $order,
        'price_max' => 3000,
        'price_min' => 200,
        'sell_rank_enabled' => false,
        'sell_ma_change_enabled' => false,
        'sell_cross_enabled' => false,
        'sell_trailing_enabled' => true,
        'sell_trailing_pct' => '10',
        'sell_time_enabled' => false,
        'sell_time_days' => null,
        'sell_bracket_enabled' => false,
    ],
    'params' => $params,
];

return [
    'prefix' => 'CK1',
    'columns' => ['ルール', '軸', '並べ方'],
    'conditions' => [
        $rule('CK1-R1-MA20-TURNOVER', 'DB との突き合わせ ①（2026-11-11）。MA20 0.2〜1.2%／売買代金の高い順',
            [['period' => 20, 'min_rate' => '0.2', 'max_rate' => '1.2', 'weight' => '0']], 'turnover', null, 'desc', ['①', 'MA20 0.2〜1.2%', '売買代金の高い順']),
        $rule('CK1-R2-MA10-MA65', 'DB との突き合わせ ②（2026-11-11）。MA10 0.2〜1.2%／MA65 の上昇率の高い順',
            [['period' => 10, 'min_rate' => '0.2', 'max_rate' => '1.2', 'weight' => '0']], 'ma_single', 65, 'desc', ['②', 'MA10 0.2〜1.2%', 'MA65 の上昇率の高い順']),
        $rule('CK1-R3-MA20DOWN-MA15LOW', 'DB との突き合わせ ③（2026-11-11）。MA20 −1.0% 未満（下限なし）／MA15 の上昇率の低い順',
            [['period' => 20, 'min_rate' => null, 'max_rate' => '-1.0', 'weight' => '0']], 'ma_single', 15, 'asc', ['③', 'MA20 −1.0% 未満', 'MA15 の上昇率の低い順']),
    ],
];

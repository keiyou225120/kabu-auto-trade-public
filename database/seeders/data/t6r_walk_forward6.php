<?php

/**
 * 改修のチェックとバックテスト確認（2026-11-11 依頼）。ウォークフォワード第6回（探す 6 か月）の各回のルールを、その回の試す期間 3 か月で回す。
 * 実行時に --markets=0111、期間は各条件の memo の試す期間。300 万円・保有 10・株価 200〜3,000 円・トレーリング 10%。
 */
$rule = fn (string $name, string $period, int $ma, string $min, string $max, string $source, ?int $scorePeriod, string $order) => [    'input' => [
        'name' => $name,
        'capital' => 3_000_000,
        'target_holdings' => 10,
        'buy_timing' => 'open',
        'sell_timing' => 'open',
        'memo' => "ウォークフォワード第6回の手順のルール（2026-11-11）。試す期間 {$period}。MA{$ma} {$min}〜{$max}%／{$order}",
        'buy_mas' => [['period' => $ma, 'min_rate' => $min, 'max_rate' => $max, 'weight' => '0']],
        'buy_relations' => [],
        'buy_crosses' => [],
        'buy_breakout_enabled' => false,
        'buy_volume_enabled' => false,
        'buy_volatility_enabled' => false,
        'score_source' => $source,
        'score_period' => $scorePeriod,
        'score_order' => 'desc',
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
    'params' => [$period, "MA{$ma} {$min}〜{$max}%", $order],
];

return [
    'prefix' => 'T6R',
    'columns' => ['試す期間', '軸', '並べ方'],
    'conditions' => [
        $rule('T6R-3', '2025-11-01〜2026-01-31', 20, '0.2', '1.2', 'turnover', null, '売買代金の高い順'),
        $rule('T6R-4', '2025-12-01〜2026-02-28', 5, '0.2', '1.1', 'turnover', null, '売買代金の高い順'),
        $rule('T6R-5', '2026-01-01〜2026-03-31', 10, '0.2', '1.2', 'ma_single', 65, 'MA65 上昇率の高い順'),
        $rule('T6R-6', '2026-02-01〜2026-04-30', 5, '0.5', '1.5', 'ma_single', 60, 'MA60 上昇率の高い順'),
        $rule('T6R-7', '2026-03-01〜2026-05-31', 5, '0.5', '1.5', 'ma_single', 60, 'MA60 上昇率の高い順'),
        $rule('T6R-8', '2026-04-01〜2026-06-30', 25, '0.1', '0.9', 'ma_single', 60, 'MA60 上昇率の高い順'),
    ],
];

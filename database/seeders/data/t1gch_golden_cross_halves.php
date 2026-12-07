<?php

/**
 * 型1 ゴールデンクロスの回し直し 6 回（2026-11-03 依頼。型2 押し目と同じ前半・後半で比べるため）。
 * 設定は T1GC-A05-B15-D01-T05／T08／T10 と同じで、名前だけ前半用（H1）・後半用（H2）に分ける。
 * 接頭辞を T1GC にすると --prefix=T1GC で既存の 180 件まで対象になるので、T1GCH にする。
 */
$halves = ['H1' => '前半', 'H2' => '後半'];
$conditions = [];
foreach ([5, 8, 10] as $trailing) {
    foreach ($halves as $half => $halfLabel) {
        $conditions[] = [
            'input' => [
                'name' => sprintf('T1GCH-A05-B15-D01-T%02d-%s', $trailing, $half),
                'capital' => 10_000_000,
                'target_holdings' => 10,
                'buy_timing' => 'open',
                'sell_timing' => 'open',
                'memo' => "型1 ゴールデンクロス 前半後半の回し直し（2026-11-03）{$halfLabel}用",
                'buy_mas' => [
                    ['period' => 5, 'min_rate' => '-100', 'weight' => '0'],
                    ['period' => 15, 'min_rate' => '-100', 'weight' => '0'],
                ],
                'buy_relations' => [],
                'buy_crosses' => [['x' => 5, 'y' => 15, 'days' => 1]],
                'buy_breakout_enabled' => false,
                'buy_volume_enabled' => true,
                'buy_volume_period' => 20,
                'buy_volume_min_ratio' => null,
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
            'params' => ['MA5', 'MA15', 1, $trailing, $halfLabel],
        ];
    }
}

return [
    'prefix' => 'T1GCH',
    'columns' => ['MA_A', 'MA_B', 'クロスから日数', 'トレーリング率(%)', '期間'],
    'conditions' => $conditions,
];

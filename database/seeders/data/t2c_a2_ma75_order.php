<?php

/**
 * 検証第2弾 第10回：候補 A2 を「MA75 上昇率の高い順」で買うバックテスト 14 回（2026-11-09 依頼）。第8回（t2b_narrow_band.php）の A2 と同じ買い条件で、点数だけ変える。
 * 点数：MA20 の係数 0、MA75 の係数 1。MA75 は最低上昇率 −100%（足切りなし）・上限なし。
 * 基本 8 回：保有数（10・30）× 売り（トレーリング 10% だけ／時間切れ 20 日だけ）× 期間（前半 H1・後半 H2）。
 * 開始日ずらし 6 回：保有 10・トレーリング 10% で開始日を変える（条件名の末尾 S0515 など。結果 CSV で別の行にするため、条件を分ける）。
 * 実行時に --markets=0111。資金は保有数 × 100 万円。
 */
$sells = ['TR10' => 'トレーリング10%', 'TE20' => '時間切れ20日'];
$runs = [];
foreach ([10, 30] as $holdings) {
    foreach ($sells as $sellKey => $sellLabel) {
        $runs[] = [$holdings, $sellKey, 'H1', '前半', '2025-05-01'];
        $runs[] = [$holdings, $sellKey, 'H2', '後半', '2025-12-01'];
    }
}
foreach ([['S0515', '前半', '2025-05-15'], ['S0602', '前半', '2025-06-02'], ['S0616', '前半', '2025-06-16'],
          ['S1215', '後半', '2025-12-15'], ['S0105', '後半', '2026-01-05'], ['S0119', '後半', '2026-01-19']] as [$key, $half, $start]) {
    $runs[] = [10, 'TR10', $key, $half, $start];
}

$conditions = [];
foreach ($runs as [$holdings, $sellKey, $suffix, $halfLabel, $start]) {
    $conditions[] = [
        'input' => [
            'name' => sprintf('T2C-A2-P%03d-%s-%s', $holdings, $sellKey, $suffix),
            'capital' => 1_000_000 * $holdings,
            'target_holdings' => $holdings,
            'buy_timing' => 'open',
            'sell_timing' => 'open',
            'memo' => "検証第2弾 第10回 A2 を MA75 順で買う（2026-11-09）{$halfLabel}・開始 {$start}",
            'buy_mas' => [
                // 足切り：MA20 の上昇率 0.3 以上 0.6 未満。点数には入れない（係数 0）
                ['period' => 20, 'min_rate' => '0.3', 'max_rate' => '0.6', 'weight' => '0'],
                // 並べ方：MA75 の上昇率の高い順（係数 1）。足切りはしない（−100% より下がる MA はない）
                ['period' => 75, 'min_rate' => '-100', 'weight' => '1'],
            ],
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
        'params' => [$holdings, $sells[$sellKey], $halfLabel, $start],
    ];
}

return [
    'prefix' => 'T2C',
    'columns' => ['保有数', '売り', '期間', '開始日'],
    'conditions' => $conditions,
];

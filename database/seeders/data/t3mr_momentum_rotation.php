<?php

/**
 * 型3（分散ローテ型）本体のバックテスト 360 回（2026-11-04 依頼）。
 * 保有数 × L（MA10〜75 の最低上昇率）× k（MA5 の最低上昇率 ＝ L × k）× 売り 5 種 × 期間（前半 H1・後半 H2）の全組み合わせ（4 × 3 × 3 × 5 × 2）。
 * H1 と H2 は同じ設定で、名前だけが違う（H1 は前半、H2 は後半の期間で実行する）。
 *
 * - conditions[].input：条件の入力（画面から送るのと同じ形。SimulationConditionSeeder が入力チェックを通して登録する）
 * - columns と conditions[].params：結果 CSV（backtest:results-csv）の「組み合わせ」の列の見出しと値。使わない列は空欄
 */
$halves = ['H1' => '前半', 'H2' => '後半'];
// 売り：順位（許容順位 ＝ 保有数 × 倍率）、またはトレーリング率
$sells = ['R1' => ['rank' => 1], 'R2' => ['rank' => 2], 'TR03' => ['trailing' => 3], 'TR05' => ['trailing' => 5], 'TR10' => ['trailing' => 10]];

$conditions = [];
foreach ([3, 5, 10, 20] as $holdings) {
    foreach (['050' => '0.5', '100' => '1', '150' => '1.5'] as $lKey => $l) {
        foreach (['10' => '1', '15' => '1.5', '20' => '2'] as $kKey => $k) {
            foreach ($sells as $sellKey => $sell) {
                foreach ($halves as $half => $halfLabel) {
                    $ma5Rate = rtrim(rtrim(bcmul($l, $k, 2), '0'), '.');
                    $rankN = isset($sell['rank']) ? $holdings * $sell['rank'] : null;
                    $trailing = $sell['trailing'] ?? null;
                    $conditions[] = [
                        'input' => [
                            'name' => sprintf('T3MR-P%02d-L%s-K%s-%s-%s', $holdings, $lKey, $kKey, $sellKey, $half),
                            'capital' => 1_000_000 * $holdings,
                            'target_holdings' => $holdings,
                            'buy_timing' => 'open',
                            'sell_timing' => 'open',
                            'memo' => "型3 本体 360回（2026-11-04）{$halfLabel}用",
                            // MA10〜75 はトレンドの担保（L）、MA5 は直近の上振れの担保（L × k）。点数は MA75 だけ
                            'buy_mas' => [
                                ['period' => 5, 'min_rate' => $ma5Rate, 'weight' => '0'],
                                ['period' => 10, 'min_rate' => $l, 'weight' => '0'],
                                ['period' => 25, 'min_rate' => $l, 'weight' => '0'],
                                ['period' => 50, 'min_rate' => $l, 'weight' => '0'],
                                ['period' => 75, 'min_rate' => $l, 'weight' => '1'],
                            ],
                            'buy_relations' => [
                                ['a' => 'price', 'b' => 5], ['a' => 5, 'b' => 10], ['a' => 10, 'b' => 25], ['a' => 25, 'b' => 50], ['a' => 50, 'b' => 75],
                            ],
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
                        'params' => [
                            $holdings, $l, $k, $ma5Rate,
                            $rankN !== null ? '順位' : 'トレーリング', $rankN, $trailing,
                            $halfLabel,
                        ],
                    ];
                }
            }
        }
    }
}

return [
    'prefix' => 'T3MR',
    'columns' => ['保有数', 'L(%)', 'k(倍)', 'MA5最低上昇率(%)', '売り方', '許容順位', 'トレーリング率(%)', '期間'],
    'conditions' => $conditions,
];

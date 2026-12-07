<?php

/**
 * 型2（勝率重視型）押し目のバックテスト 256 回（2026-11-03 依頼）。
 * 入り方 × 担保（MA75 の最低上昇率）× 売り（トレーリング 4 通り＋利確/損切り 4 通り）× 期間（前半 H1・後半 H2）の全組み合わせ（4 × 4 × 8 × 2）。
 * H1 と H2 は同じ設定で、名前だけが違う（H1 は前半、H2 は後半の期間で実行する）。
 *
 * - conditions[].input：条件の入力（画面から送るのと同じ形。SimulationConditionSeeder が入力チェックを通して登録する）
 * - columns と conditions[].params：結果 CSV（backtest:results-csv）の「組み合わせ」の列の見出しと値。使わない列は空欄
 */
// 入り方：上に抜ける側 x と抜かれる側 y（1 日以内）
$entries = [
    'P05' => ['x' => 'price', 'y' => 5, 'label' => '株価がMA5を上抜け'],
    'P10' => ['x' => 'price', 'y' => 10, 'label' => '株価がMA10を上抜け'],
    'P15' => ['x' => 'price', 'y' => 15, 'label' => '株価がMA15を上抜け'],
    'X0515' => ['x' => 5, 'y' => 15, 'label' => 'MA5がMA15を上抜け'],
];
// 担保：MA75 の 1 日あたりの最低上昇率（%）
$guards = ['G010' => '0.1', 'G030' => '0.3', 'G050' => '0.5', 'G100' => '1'];
// 売り：トレーリング率、または利確・損切り（時間切れ 10 日）
$sells = [];
foreach ([3, 5, 8, 10] as $pct) {
    $sells[sprintf('TR%02d', $pct)] = ['trailing' => $pct];
}
foreach ([[10, 5], [10, 3], [5, 5], [5, 3]] as [$tp, $sl]) {
    $sells[sprintf('TP%02dSL%02d', $tp, $sl)] = ['tp' => $tp, 'sl' => $sl];
}
$halves = ['H1' => '前半', 'H2' => '後半'];

$conditions = [];
foreach ($entries as $entryKey => $entry) {
    foreach ($guards as $guardKey => $minRate) {
        foreach ($sells as $sellKey => $sell) {
            foreach ($halves as $half => $halfLabel) {
                $trailing = $sell['trailing'] ?? null;
                // 入り方に使う MA は上抜けの判定のためだけに登録する（最低上昇率 −100%＝足切りなし、係数 0＝点数に入れない）
                $entryMas = array_values(array_filter([$entry['x'], $entry['y']], 'is_int'));
                $conditions[] = [
                    'input' => [
                        'name' => "T2PB-{$entryKey}-{$guardKey}-{$sellKey}-{$half}",
                        'capital' => 10_000_000,
                        'target_holdings' => 10,
                        'buy_timing' => 'open',
                        'sell_timing' => 'open',
                        'memo' => "型2 押し目 256回（2026-11-03）{$halfLabel}用",
                        'buy_mas' => [
                            ...array_map(fn (int $period) => ['period' => $period, 'min_rate' => '-100', 'weight' => '0'], $entryMas),
                            // 担保の線。点数の元もこの MA75 の上昇率（係数 1）
                            ['period' => 75, 'min_rate' => $minRate, 'weight' => '1'],
                        ],
                        'buy_relations' => [['a' => 'price', 'b' => 75]],
                        'buy_crosses' => [['x' => $entry['x'], 'y' => $entry['y'], 'days' => 1]],
                        'buy_breakout_enabled' => false,
                        'buy_volume_enabled' => false,
                        'score_source' => 'ma_rate',
                        'price_max' => 10_000,
                        'price_min' => null,
                        'sell_rank_enabled' => false,
                        'sell_ma_change_enabled' => false,
                        'sell_cross_enabled' => false,
                        'sell_trailing_enabled' => $trailing !== null,
                        'sell_trailing_pct' => $trailing !== null ? (string) $trailing : null,
                        'sell_time_enabled' => $trailing === null,
                        'sell_time_days' => $trailing === null ? 10 : null,
                        'sell_bracket_enabled' => $trailing === null,
                        'sell_take_profit_pct' => $trailing === null ? (string) $sell['tp'] : null,
                        'sell_stop_loss_pct' => $trailing === null ? (string) $sell['sl'] : null,
                    ],
                    'params' => [
                        $entry['label'], $minRate,
                        $trailing !== null ? 'トレーリング' : '利確・損切り',
                        $trailing, $sell['tp'] ?? null, $sell['sl'] ?? null,
                        $halfLabel,
                    ],
                ];
            }
        }
    }
}

return [
    'prefix' => 'T2PB',
    'columns' => ['入り方', 'MA75最低上昇率(%)', '売り方', 'トレーリング率(%)', '利確(%)', '損切り(%)', '期間'],
    'conditions' => $conditions,
];

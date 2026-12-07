<?php

/**
 * 型1（損小利大型）高値更新のバックテスト 80 通り（2026-11-02 依頼）。
 * 高値の期間 N × 点数の元 × トレーリング幅 × 期間（前半 H1・後半 H2）の全組み合わせ（2 × 5 × 4 × 2）。
 * H1 と H2 は同じ設定で、名前だけが違う（H1 は前半、H2 は後半の期間で実行する）。
 *
 * - conditions[].input：条件の入力（画面から送るのと同じ形。SimulationConditionSeeder が入力チェックを通して登録する）
 * - columns と conditions[].params：結果 CSV（backtest:results-csv）の「組み合わせ」の列の見出しと値
 */
$halves = ['H1' => '前半', 'H2' => '後半'];
$conditions = [];
foreach ([60, 120] as $n) {
    foreach ([5, 25, 50, 75, 'VOL'] as $score) {
        foreach ([5, 8, 10, 15] as $trailing) {
            foreach ($halves as $half => $halfLabel) {
                $byVolume = $score === 'VOL';
                $conditions[] = [
                    'input' => [
                        'name' => sprintf('T1HH-N%03d-%s-T%02d-%s', $n, $byVolume ? 'VOL' : sprintf('MA%02d', $score), $trailing, $half),
                        'capital' => 10_000_000,
                        'target_holdings' => 10,
                        'buy_timing' => 'open',
                        'sell_timing' => 'open',
                        'memo' => "型1 高値更新 80通り（2026-11-02）{$halfLabel}用",
                        // MA は点数のためだけに登録する（最低上昇率 −100%＝足切りなし）。
                        // 点数が出来高倍率のときも MA は 1 本以上必要なので、遡りを増やさない MA5 を係数 0 で入れる
                        'buy_mas' => [['period' => $byVolume ? 5 : $score, 'min_rate' => '-100', 'weight' => $byVolume ? '0' : '1']],
                        'buy_relations' => [],
                        'buy_crosses' => [],
                        'buy_breakout_enabled' => true,
                        'buy_breakout_period' => $n,
                        'buy_breakout_days' => 3,
                        'buy_volume_enabled' => $byVolume,
                        'buy_volume_period' => 20,
                        'buy_volume_min_ratio' => null, // 足切りなし（点数だけに使う）
                        'score_source' => $byVolume ? 'volume_ratio' : 'ma_rate',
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
                    'params' => [$n, $byVolume ? '出来高倍率' : "MA{$score}の上昇率", $trailing, $halfLabel],
                ];
            }
        }
    }
}

return [
    'prefix' => 'T1HH',
    'columns' => ['N', '点数の元', 'トレーリング率(%)', '期間'],
    'conditions' => $conditions,
];

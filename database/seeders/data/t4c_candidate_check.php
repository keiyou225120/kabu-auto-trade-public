<?php

/**
 * 第4弾の候補をアプリで確かめる 4 本（2026-11-19 依頼。改修要件書「第4弾の候補をアプリで確かめる」）。
 * 月末だけ判断・株価 200〜3,000 円を先に調整前の終値で当てる・52 週高値への近さ／12-1 モメンタム／1 か月の上がり方のどれかが
 * 下から○% なら外す・売買代金の 20 営業日平均の高い順に上位 N・入り続ける銘柄は持ち続ける（売り A：保持する順位 N）。
 * 運用額 × 保有数（600 万 × 20、300 万 × 10）× 外す割合（30%・0%）
 *
 * - conditions[].input：条件の入力（画面から送るのと同じ形。SimulationConditionSeeder が入力チェックを通して登録する）
 * - columns と conditions[].params：結果 CSV（backtest:results-csv）の「組み合わせ」の列の見出しと値
 */
$conditions = [];
// 5 本目（2026-11-19 追加）：300 万 × 10・外す 30%・20 位まで持つ（売り A の保持する順位 20。入れ替えのゆとり）
foreach ([[6_000_000, 20, '30', 20], [6_000_000, 20, '0', 20], [3_000_000, 10, '30', 10], [3_000_000, 10, '0', 10], [3_000_000, 10, '30', 20]] as [$capital, $holdings, $cut, $keep]) {
    {
        $conditions[] = [
            'input' => [
                'name' => sprintf('T4C-%d万-保有%d-外す%s', $capital / 10_000, $holdings, $cut).($keep === $holdings ? '' : "-保持{$keep}"),
                'capital' => $capital,
                'target_holdings' => $holdings,
                'buy_timing' => 'open',
                'sell_timing' => 'open',
                'memo' => '第4弾の候補をアプリで確かめる（2026-11-19）',
                'buy_mas' => [],
                'buy_relations' => [],
                'buy_crosses' => [],
                'buy_breakout_enabled' => false,
                'buy_volume_enabled' => false,
                'score_source' => 'turnover',
                'score_period' => 20,
                'score_order' => 'desc',
                'decision_frequency' => 'month_end',
                'cut_factors' => $cut === '0' ? [] : ['high52', 'mom12_1', 'ret1m'],
                'cut_pct' => $cut === '0' ? null : $cut,
                'price_filter' => 'before_raw',
                'price_max' => 3_000,
                'price_min' => 200,
                'sell_rank_enabled' => true,
                'sell_rank_n' => $keep,
                'sell_ma_change_enabled' => false,
                'sell_cross_enabled' => false,
                'sell_trailing_enabled' => false,
                'sell_time_enabled' => false,
                'sell_bracket_enabled' => false,
            ],
            'params' => [$capital, $holdings, $cut, $keep],
        ];
    }
}

return [
    'prefix' => 'T4C',
    'columns' => ['運用額', '保有数', '外す割合(%)', '保持する順位'],
    'conditions' => $conditions,
];

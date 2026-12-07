<?php

/**
 * 第5弾のルール G（2026-11-27、検証担当の第5回で判定 A。試運転「テスト」で使う）。
 * 月末だけ判断・株価 200〜3,000 円を先に調整前の終値で当てる・値動きの大きさ 60 日の上から 30% を外す・
 * 売買代金の 20 営業日平均の高い順に上位 10・10 位から落ちたら売る（売り A：保持する順位 10）・余ったお金で株数を足す。
 * 揺らし：12 位まで持つ（保持する順位 12）、運用額 600 万。G2：持っている株は 3,000 円を超えても持ち続ける（2026-11-28）
 *
 * - conditions[].input：条件の入力（画面から送るのと同じ形。SimulationConditionSeeder が入力チェックを通して登録する）
 * - columns と conditions[].params：結果 CSV（backtest:results-csv）の「組み合わせ」の列の見出しと値
 */
$conditions = [];
// G2（2026-11-28 追加）：持っている株は 3,000 円を超えても持ち続ける（検証担当の app_match6.py の HOLD_OVER=1）
foreach ([[3_000_000, 10, false], [3_000_000, 12, false], [6_000_000, 10, false], [3_000_000, 10, true]] as [$capital, $keep, $holdOver]) {
    $conditions[] = [
        'input' => [
            'name' => sprintf('%s-%d万-保有10-値動き外す30', $holdOver ? 'G2' : 'G', $capital / 10_000).($keep === 10 ? '' : "-保持{$keep}").($holdOver ? '-超えても持つ' : ''),
            'capital' => $capital,
            'target_holdings' => 10,
            'buy_timing' => 'open',
            'sell_timing' => 'open',
            'memo' => '第5弾のルール G（2026-11-27）。値動きの大きい株を外し、余ったお金で株数を足す',
            'buy_mas' => [],
            'buy_relations' => [],
            'buy_crosses' => [],
            'buy_breakout_enabled' => false,
            'buy_volume_enabled' => false,
            'score_source' => 'turnover',
            'score_period' => 20,
            'score_order' => 'desc',
            'decision_frequency' => 'month_end',
            'cut_factors' => ['vol60'],
            'cut_pct' => '30',
            'price_filter' => 'before_raw',
            'fill_cash' => true,
            'hold_over_max' => $holdOver,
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
        'params' => [$capital, $keep, $holdOver ? '超えても持つ' : ''],
    ];
}

return [
    'prefix' => 'G',
    'columns' => ['運用額', '保持する順位', '上限を超えた持ち株'],
    'conditions' => $conditions,
];

<?php

namespace App\Services\Trading;

use App\Models\Portfolio;
use App\Models\PortfolioPosition;
use Illuminate\Support\Facades\DB;

/**
 * 確かめ用の運用の帳簿と、バックテスト結果を比べる（docs/06 §9、replay・try-broker の売買ルール版）。
 * 日ごとの評価額（運用額 ＋ 累積損益。差 1 円以内なら一致）と、売買（銘柄・買った日・売った日・株数）
 */
final class BacktestComparison
{
    /** @return array{matched: bool, lines: list<string>} */
    public static function compare(Portfolio $portfolio, int $runId): array
    {
        $ledger = $portfolio->daily()->orderBy('date')->pluck('value', 'date')->map(fn ($v) => (float) $v)->all();
        $theirsDaily = DB::table('backtest_daily')->where('backtest_run_id', $runId)->orderBy('date')->pluck('cumulative_pnl', 'date')
            ->map(fn ($v) => $portfolio->capital + (float) $v)->all();
        $diffDays = array_values(array_filter(array_keys($theirsDaily), fn ($d) => abs(($ledger[$d] ?? INF) - $theirsDaily[$d]) > 1.0));
        $buys = DB::table('backtest_trades')->where('backtest_run_id', $runId)->where('side', 'buy')->get();
        $sells = DB::table('backtest_trades')->where('backtest_run_id', $runId)->whereIn('side', ['sell', 'delist'])->get()->keyBy('buy_trade_id');
        $theirs = $buys->map(fn ($b) => [$b->code, $b->execution_date, $sells[$b->id]->execution_date ?? '', (int) $b->quantity])
            ->sortBy(fn ($t) => $t[1].$t[0])->values()->all();
        $mine = $portfolio->positions()->orderBy('buy_date')->orderBy('code')->get()
            ->map(fn ($p) => [$p->code, $p->buy_date, $p->status === PortfolioPosition::STATUS_CLOSED ? $p->sell_date : '', $p->shares])->all();

        $lines = [
            sprintf('結果 %d の評価額 %s 円', $runId, $theirsDaily === [] ? '—' : number_format(end($theirsDaily))),
            '日ごとの評価額：'.($diffDays === [] ? 'すべての日で一致（差 1 円以内、'.count($theirsDaily).' 日）' : count($diffDays).' 日で不一致（最初 '.$diffDays[0].'）'),
            '売買（銘柄・買った日・売った日・株数）：'.($mine === $theirs ? '一致（'.count($mine).' 件）' : '不一致（帳簿 '.count($mine).' 件／バックテスト '.count($theirs).' 件）'),
        ];
        if ($mine !== $theirs) {
            $key = fn ($a, $b) => strcmp(json_encode($a), json_encode($b));
            foreach (array_slice(array_values(array_udiff($mine, $theirs, $key)), 0, 5) as $m) {
                $lines[] = '  帳簿だけ：'.implode(' ', $m);
            }
            foreach (array_slice(array_values(array_udiff($theirs, $mine, $key)), 0, 5) as $t) {
                $lines[] = '  バックテストだけ：'.implode(' ', $t);
            }
        }

        return ['matched' => $diffDays === [] && $mine === $theirs, 'lines' => $lines];
    }
}

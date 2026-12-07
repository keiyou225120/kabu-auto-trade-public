<?php

namespace App\Services\Trading;

use App\Domain\Backtest\MarketAverage;
use App\Models\Notification;
use App\Models\PlannedOrder;
use App\Models\Portfolio;
use App\Models\PortfolioDecision;
use App\Models\PortfolioMonth;
use App\Models\Stock;
use App\Services\Backtest\BacktestTarget;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 売買ルールを使う運用の、月ごとの成績・見直しの合図・確かめ用の CSV（docs/06 §9、2026-11-24）。
 *
 * - 月の最後の営業日の夕方：その月の成績（前の月末から今月末まで）と市場平均を portfolio_months に残し、見直しの合図を判定してお知らせに出す。
 *   合図：① 6 か月続けて市場平均を下回る ② 直近 12 か月の合計で市場平均を下回る ③ その月の損益率が −15% 以下
 * - 判断の日の夕方：CSV の自動書き出しが ON の運用は、その日の判断の CSV を書き出す（月ごと・判断・予定・約定の 4 つ）。
 *   手で書き出すときは任意の日を選べる（その日までの月ごと・その日か直前の判断・そこからの予定・約定）
 * 損益率は、その月の損益 ÷ 前の月末の評価額（最初の月は運用額。2026-11-27、余ったお金で株数を足すと複利になるため。検証担当の公平な数え方と同じ）。市場平均は、売買ルールの対象（その日にプライムだった普通株）で、前の月末の調整前終値が株価の範囲内の銘柄の等金額平均。上場廃止は最後の値で数える
 */
final class MonthlyReport
{
    public const STREAK_MONTHS = 6;

    public const SUM_MONTHS = 12;

    public const LOSS_PCT = -15.0;

    public const SIGNAL_LABELS = [
        'streak' => self::STREAK_MONTHS.' か月続けて市場平均を下回った',
        'sum' => '直近 '.self::SUM_MONTHS.' か月の合計で市場平均を下回った',
        'loss' => 'その月の損益率が '.self::LOSS_PCT.'% 以下',
    ];

    public function __construct(private readonly Notifier $notifier = new Notifier) {}

    /** 夕方の判定のあとに呼ぶ。失敗しても判定と注文は止めない（お知らせに出す） */
    public function afterEvening(Collection $portfolios, string $date): void
    {
        $monthEnd = substr(TradingCalendar::nextBusinessDay($date), 0, 7) !== substr($date, 0, 7);
        foreach ($portfolios as $p) {
            try {
                if ($monthEnd) {
                    $this->closeMonth($p, $date);
                }
                if ($p->csv_auto && PortfolioDecision::where(['portfolio_id' => $p->id, 'date' => $date])->exists()) {
                    $files = $this->write($p, $date, self::directory());
                    $this->notifier->notify("csv:{$p->id}:{$date}", 'csv', Notification::LEVEL_INFO,
                        "{$p->name}：{$date} の判断の CSV を書き出しました",
                        '書き出した '.count($files).' ファイルは、検証担当が書き出し先のフォルダから直接読みます。', $p, $date);
                }
            } catch (Throwable $e) {
                Log::error('月ごとの成績・CSV の書き出しに失敗しました', ['portfolio_id' => $p->id, 'date' => $date, 'exception' => $e]);
                $this->notifier->notify("csv_error:{$p->id}:{$date}", 'csv', Notification::LEVEL_WARN,
                    "{$p->name}：月ごとの成績・CSV の書き出しに失敗しました（{$date}）", '判定と注文はふだんどおりです。詳しくは storage/logs。', $p, $date);
            }
        }
    }

    /** その月の成績を残し、見直しの合図を判定する（同じ月末は作り直す） */
    public function closeMonth(Portfolio $portfolio, string $date): PortfolioMonth
    {
        $values = $portfolio->daily()->where('date', '<=', $date)->orderBy('date')->pluck('value', 'date')->map(fn ($v) => (float) $v);
        $previous = $portfolio->months()->where('to_date', '<', $date)->orderByDesc('to_date')->first();
        $from = $previous?->to_date ?? $values->keys()->first();
        $fromValue = $previous === null ? (float) $portfolio->capital : (float) $previous->value;
        $value = (float) $values[$date];
        $pnl = $value - $fromValue;
        // 損益率は前の月末の評価額に対して（2026-11-27。余ったお金で株数を足すルールは複利になり、運用額で割ると、お金が増えた後の月を大きく数えてしまう）
        $return = $fromValue > 0 ? $pnl / $fromValue * 100 : 0.0;
        $market = $this->marketReturn($portfolio, $from, $date);
        $maxDd = (float) $portfolio->daily()->where('date', '<=', $date)->min('drawdown');

        $history = $portfolio->months()->where('to_date', '<', $date)->orderByDesc('to_date')->limit(self::SUM_MONTHS - 1)->get()->reverse()->values();
        $rows = [...$history->map(fn ($m) => ['return' => $m->return_pct, 'market' => $m->market_pct])->all(), ['return' => $return, 'market' => $market]];
        $signals = self::signals($rows);

        $split = $this->cutReturns($portfolio, $from, $date);

        $month = PortfolioMonth::updateOrCreate(['portfolio_id' => $portfolio->id, 'to_date' => $date], [
            'from_date' => $from, 'value' => round($value, 2), 'pnl' => round($pnl, 2), 'return_pct' => round($return, 4),
            'market_pct' => $market === null ? null : round($market, 4), 'max_drawdown' => round($maxDd, 4), 'signals' => $signals,
            'cut_pct' => $split['cut'], 'cut_count' => $split['cut_count'], 'kept_pct' => $split['kept'], 'kept_count' => $split['kept_count'],
        ]);
        if ($signals !== []) {
            $this->notifier->notify("review_condition:{$portfolio->id}:{$date}", 'review', Notification::LEVEL_WARN,
                Notifier::level(2)."{$portfolio->name}：見直しの合図（".implode('・', array_map(fn ($s) => self::SIGNAL_LABELS[$s], $signals)).'）',
                sprintf('その月の損益率 %.2f%%／市場平均 %s。売買ルールを見直すかどうかは人が決めます。決まりは自動では変えません。', $return, $market === null ? '—' : sprintf('%.2f%%', $market)),
                $portfolio, $date);
        }

        return $month;
    }

    /**
     * 見直しの合図（DB を知らない計算）
     *
     * @param  list<array{return: float, market: ?float}>  $months  古い順。最後がその月。return は前の月末の評価額に対する損益率（%）
     * @return list<string> 当たった合図（streak・sum・loss）
     */
    public static function signals(array $months): array
    {
        $signals = [];
        $recent = array_slice($months, -self::STREAK_MONTHS);
        if (count($recent) === self::STREAK_MONTHS && array_filter($recent, fn ($m) => $m['market'] === null || $m['return'] >= $m['market']) === []) {
            $signals[] = 'streak';
        }
        $year = array_slice($months, -self::SUM_MONTHS);
        if (count($year) === self::SUM_MONTHS && array_filter($year, fn ($m) => $m['market'] === null) === []
            && array_sum(array_column($year, 'return')) < array_sum(array_column($year, 'market'))) {
            $signals[] = 'sum';
        }
        if ($months !== [] && end($months)['return'] <= self::LOSS_PCT) {
            $signals[] = 'loss';
        }

        return $signals;
    }

    /**
     * 見張りの参考値（2026-11-25）：$from の判断で外した銘柄と、外さなかった（並べた）銘柄の、$from → $to の平均騰落率と件数。
     * 測り方は市場平均と同じ（終値の等金額平均、上場廃止は最後の値）。$from に判断がなければ空
     *
     * @return array{cut: ?float, cut_count: ?int, kept: ?float, kept_count: ?int}
     */
    public function cutReturns(Portfolio $portfolio, string $from, string $to): array
    {
        $decision = PortfolioDecision::where(['portfolio_id' => $portfolio->id, 'date' => $from])->first();
        if ($decision === null || $decision->kept_codes === null) {
            return ['cut' => null, 'cut_count' => null, 'kept' => null, 'kept_count' => null];
        }
        $cut = array_column(array_filter($decision->candidates, fn ($c) => $c['decision'] === 'cut'), 'code');
        [$cutRate, $cutCount] = $this->averageReturn($cut, $from, $to);
        [$keptRate, $keptCount] = $this->averageReturn($decision->kept_codes, $from, $to);

        return ['cut' => $cutRate === null ? null : round($cutRate, 4), 'cut_count' => $cutCount, 'kept' => $keptRate === null ? null : round($keptRate, 4), 'kept_count' => $keptCount];
    }

    /**
     * 銘柄の $from の終値 → $to まで（上場廃止はその前の最後の日）の終値の、等金額平均の騰落率（%）と、数えた銘柄の数
     *
     * @param  list<string>  $codes
     * @return array{0: ?float, 1: int}
     */
    private function averageReturn(array $codes, string $from, string $to): array
    {
        $prices = [];
        foreach (array_chunk($codes, 500) as $chunk) {
            $start = DB::table('daily_quotes')->where('date', $from)->whereIn('code', $chunk)->whereNotNull('adj_close')->pluck('adj_close', 'code');
            $latest = DB::table('daily_quotes')->whereIn('code', $chunk)->whereBetween('date', [$from, $to])->whereNotNull('adj_close')->groupBy('code')->selectRaw('code, max(date) as last_date');
            $end = DB::table('daily_quotes as q')->joinSub($latest, 'l', fn ($j) => $j->on('q.code', '=', 'l.code')->on('q.date', '=', 'l.last_date'))->pluck('q.adj_close', 'q.code');
            foreach ($start as $code => $v) {
                $prices[] = ['start' => $v, 'end' => $end[$code] ?? null];
            }
        }
        $result = MarketAverage::equalWeightReturn($prices);

        return [$result['rate'] === null ? null : (float) $result['rate'], $result['count']];
    }

    /** 市場平均の騰落率（%）：$from にその日の対象だった普通株で、$from の調整前終値が株価の範囲内の銘柄の等金額平均 */
    public function marketReturn(Portfolio $portfolio, string $from, string $to): ?float
    {
        $condition = $portfolio->condition();
        $target = $portfolio->targetSpec();
        $markets = BacktestTarget::eligibleMarkets($target);
        $codes = array_flip(BacktestTarget::codes($target));
        $start = DB::table('daily_quotes as q')->where('q.date', $from)->whereNotNull('q.adj_close')
            ->when($markets !== null, fn ($q) => $q->join('daily_metrics as m', fn ($j) => $j->on('m.code', '=', 'q.code')->on('m.date', '=', 'q.date'))->whereIn('m.market_code', $markets))
            ->where('q.close', '<=', $condition->priceMax)->when($condition->priceMin !== null, fn ($q) => $q->where('q.close', '>=', $condition->priceMin))
            ->pluck('q.adj_close', 'q.code')->filter(fn ($v, $code) => isset($codes[$code]));
        $latest = DB::table('daily_quotes')->whereBetween('date', [$from, $to])->whereNotNull('adj_close')->groupBy('code')->selectRaw('code, max(date) as last_date');
        $end = DB::table('daily_quotes as q')->joinSub($latest, 'l', fn ($j) => $j->on('q.code', '=', 'l.code')->on('q.date', '=', 'l.last_date'))->pluck('q.adj_close', 'q.code');
        $rate = MarketAverage::equalWeightReturn($start->map(fn ($v, $code) => ['start' => $v, 'end' => $end[$code] ?? null])->values())['rate'];

        return $rate === null ? null : (float) $rate;
    }

    /** CSV の置き場所（プロジェクトのフォルダからの相対なら、その中） */
    public static function directory(): string
    {
        $dir = (string) config('trading.report_dir');

        return str_starts_with($dir, '/') ? $dir : base_path($dir);
    }

    /**
     * 判断の日の CSV を書き出す（月ごと・判断・予定・約定の 4 ファイル）。戻り値は書いたファイルのパス
     *
     * @return list<string>
     */
    public function write(Portfolio $portfolio, string $date, string $dir): array
    {
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $prefix = sprintf('%s/運用%d_%s_', $dir, $portfolio->id, $date);
        $files = [];
        foreach ($this->tables($portfolio, $date) as $name => $rows) {
            $path = "{$prefix}{$name}.csv";
            $handle = fopen($path, 'w');
            fwrite($handle, "\xEF\xBB\xBF"); // Excel で開いても文字化けしないように
            foreach ($rows as $row) {
                fputcsv($handle, $row, escape: '');
            }
            fclose($handle);
            $files[] = $path;
        }

        return $files;
    }

    /** @return array<string, list<list<mixed>>> ファイル名 => 行（1 行目は見出し） */
    public function tables(Portfolio $portfolio, string $date): array
    {
        $months = [['月の始め', '月の終わり', '評価額', '損益', '損益率(%)', '市場平均(%)', '差(%)', '最大DD(%)', '見直しの合図',
            '外した銘柄の平均騰落率(%)', '外した銘柄の数', '外さなかった銘柄の平均騰落率(%)', '外さなかった銘柄の数']];
        foreach ($portfolio->months()->where('to_date', '<=', $date)->orderBy('to_date')->get() as $m) {
            $months[] = [$m->from_date, $m->to_date, $m->value, $m->pnl, round($m->return_pct, 4), $m->market_pct === null ? '' : round($m->market_pct, 4),
                $m->market_pct === null ? '' : round($m->return_pct - $m->market_pct, 4), round($m->max_drawdown, 4),
                implode('・', array_map(fn ($s) => self::SIGNAL_LABELS[$s] ?? $s, $m->signals)),
                $m->cut_pct ?? '', $m->cut_count ?? '', $m->kept_pct ?? '', $m->kept_count ?? ''];
        }

        // 判断：$date か、その前でいちばん近い判断の日の中身（手で書き出すときは、判断の日でない日も選べる。2026-11-24 利用者の依頼）
        $decision = PortfolioDecision::where('portfolio_id', $portfolio->id)->where('date', '<=', $date)->orderByDesc('date')->first();
        $decided = $decision?->date;
        $names = Stock::pluck('name', 'code');
        $judged = [['判断の日', '対象の件数', '外した件数', '順位', '銘柄', '社名', '終値(調整後)', '終値(調整前)', '売買代金の平均', '52週高値への近さ', '12-1モメンタム', '1か月の上がり方', '判定', '理由', '値動きの大きさ60日']];
        foreach ($decision?->candidates ?? [] as $c) {
            $f = $c['factors'] ?? [];
            $judged[] = [$decided, $decision->universe_count, $decision->cut_count, $c['rank'] ?? '', substr($c['code'], 0, 4), $names[$c['code']] ?? '',
                $c['close'], $c['raw_close'] ?? '', $c['turnover_avg'] ?? '', $f['high52'] ?? '', $f['mom12_1'] ?? '', $f['ret1m'] ?? '',
                ['buy' => '買い', 'skip' => '買わない', 'cut' => '外した'][$c['decision']] ?? $c['decision'],
                $c['decision'] === 'cut' ? implode('・', $c['cut_by'] ?? []) : ($c['skip_reason'] ?? ''), $f['vol60'] ?? ''];
        }

        // 予定：その判断の日から $date までに出した注文（売りの出し直しも入る）
        // 足した株数：余ったお金で足した分（株数に含む。2026-11-27、前からある列の並びを変えないよう最後に足す）
        $orders = [['判断の日', '売り/買い', '銘柄', '社名', '株数', '理由', '順位', '状態', '約定日', '約定株数', '約定値', '足した株数']];
        foreach ($portfolio->plannedOrders()->whereBetween('decision_date', [$decided ?? $date, $date])->orderBy('decision_date')->orderBy('side', 'desc')->orderBy('rank')->get() as $o) {
            $orders[] = $this->orderRow($o, $names);
        }

        // 約定：その判断の日の前の判断の日の次の日から $date までに約定した注文の約定値と、バックテストの考え方での値（約定日の始値）の差
        $previous = $decided === null ? null : PortfolioDecision::where('portfolio_id', $portfolio->id)->where('date', '<', $decided)->max('date');
        $fills = [['判断の日', '売り/買い', '銘柄', '社名', '株数', '約定日', '約定値', '始値(調整後)', '差(円)', '差(%)', '足した株数']];
        $filled = $portfolio->plannedOrders()->whereNotNull('filled_on')->where('filled_on', '<=', $date)
            ->when($previous !== null, fn ($q) => $q->where('filled_on', '>', $previous))->orderBy('filled_on')->orderBy('side', 'desc')->get();
        foreach ($filled as $o) {
            $open = DB::table('daily_quotes')->where('code', $o->code)->where('date', $o->filled_on)->value('adj_open');
            $fills[] = [$o->decision_date, $o->side === 'buy' ? '買い' : '売り', substr($o->code, 0, 4), $names[$o->code] ?? '', $o->filled_shares, $o->filled_on, $o->filled_price,
                $open ?? '', $open === null ? '' : round($o->filled_price - (float) $open, 4), $open === null || (float) $open == 0.0 ? '' : round(($o->filled_price / (float) $open - 1) * 100, 4),
                $o->reason_detail['filled'] ?? ''];
        }

        return ['月ごと' => $months, '判断' => $judged, '予定' => $orders, '約定' => $fills];
    }

    private function orderRow(PlannedOrder $o, $names): array
    {
        return [$o->decision_date, $o->side === 'buy' ? '買い' : '売り', substr($o->code, 0, 4), $names[$o->code] ?? '', $o->shares, $o->reason, $o->rank ?? '',
            PlannedOrder::STATUS_LABELS[$o->status] ?? $o->status, $o->filled_on ?? '', $o->filled_shares ?? '', $o->filled_price ?? '', $o->reason_detail['filled'] ?? ''];
    }
}

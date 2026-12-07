<?php

namespace App\Services\Trading;

use App\Models\BrokerSnapshot;
use App\Models\PlannedOrder;
use App\Models\Portfolio;
use App\Models\PortfolioPosition;
use App\Models\Stock;

/**
 * 自動運用の画面に出す値をまとめる（docs/06 §7）。DB は読むだけ。証券会社には問い合わせない（ログイン中かはコントローラーで見る）
 */
final class TradingOverview
{
    /**
     * 画面に出す決まりの値（市場・株価の範囲・トレーリング）。売買ルールの写しから（2026-11-24）
     *
     * @return array{market: string, price_min: float, price_max: float, trailing_pct: ?float}
     */
    public static function settings(Portfolio $portfolio): array
    {
        $c = $portfolio->condition();

        return ['market' => $portfolio->targetSpec()['markets'][0] ?? '0111', 'price_min' => (float) ($c->priceMin ?? 0), 'price_max' => (float) $c->priceMax,
            'trailing_pct' => $c->sellTrailingPct === null ? null : (float) $c->sellTrailingPct];
    }

    /** ダッシュボードの運用カード 1 枚分 */
    public function card(Portfolio $portfolio): array
    {
        $settings = self::settings($portfolio);
        $daily = $portfolio->daily()->orderBy('date')->get();
        $last = $daily->last();
        $market = null;
        $series = [];
        if ($daily->isNotEmpty()) {
            $first = $daily->first()->date;
            $m = (new MarketSnapshot($settings['market'], $settings['price_min'], $settings['price_max']))->marketSeries($first, $last->date);
            $market = $m[$last->date] ?? null;
            $series = $daily->map(fn ($d) => ['date' => $d->date, 'value' => round($d->value), 'peak' => round($d->peak),
                'market' => isset($m[$d->date]) ? round($portfolio->capital * (1 + $m[$d->date] / 100)) : null])->values()->all();
        }
        $return = $last === null ? null : ($last->value / $portfolio->capital - 1) * 100;
        $pct = $settings['trailing_pct'];
        $open = $portfolio->openPositions()->orderBy('buy_date')->orderBy('code')->get();
        $names = Stock::whereIn('code', $open->pluck('code')->merge($portfolio->plannedOrders()->pluck('code'))->unique())->pluck('name', 'code');

        return [
            'portfolio' => $portfolio,
            'last' => $last,
            'return' => $return,
            'market' => $market,
            'excess' => $return === null || $market === null ? null : $return - $market,
            'series' => $series,
            'positions' => $open->map(fn (PortfolioPosition $p) => [
                'p' => $p, 'name' => $names[$p->code] ?? '', 'line' => $pct === null ? null : $p->peak * (1 - $pct / 100),
                'unrealized' => ($p->last_price - $p->buy_price) * $p->shares,
            ])->all(),
            'orders' => $portfolio->last_decision_on === null ? collect() : $portfolio->plannedOrders()->where('decision_date', $portfolio->last_decision_on)
                ->get()->sortBy(fn ($o) => [$o->side === 'sell' ? 0 : 1, $o->rank ?? 0, $o->code])->values(),
            'names' => $names,
            'trailing_pct' => $pct,
        ];
    }

    /** 帳簿の画面：売買の履歴・月ごとの成績・注文の履歴・見直しの合図 */
    public function ledger(Portfolio $portfolio): array
    {
        $settings = self::settings($portfolio);
        $closed = $portfolio->positions()->where('status', PortfolioPosition::STATUS_CLOSED)->orderByDesc('sell_date')->orderBy('code')->get();
        $orders = $portfolio->plannedOrders()->orderByDesc('decision_date')->orderBy('side')->orderBy('rank')->orderBy('code')->limit(300)->get();
        $names = Stock::whereIn('code', $closed->pluck('code')->merge($orders->pluck('code'))->unique())->pluck('name', 'code');

        // 月ごと：前の月の最後の評価額（最初の月は運用額）から、その月の最後の評価額まで
        $monthly = [];
        $daily = $portfolio->daily()->orderBy('date')->get(['date', 'value']);
        $market = new MarketSnapshot($settings['market'], $settings['price_min'], $settings['price_max']);
        $prev = null;
        foreach ($daily->groupBy(fn ($d) => substr($d->date, 0, 7)) as $month => $days) {
            $end = $days->last();
            $base = $prev?->value ?? (float) $portfolio->capital;
            $m = $market->marketReturn($prev?->date ?? $days->first()->date, $end->date);
            $r = ($end->value / $base - 1) * 100;
            $monthly[] = ['month' => $month, 'value' => $end->value, 'return' => $r, 'market' => $m, 'excess' => $m === null ? null : $r - $m,
                'pnl' => $closed->filter(fn ($p) => substr($p->sell_date, 0, 7) === $month)->sum('pnl')];
            $prev = $end;
        }

        return [
            'closed' => $closed,
            'orders' => $orders,
            'names' => $names,
            'monthly' => array_reverse($monthly),
            'months' => $portfolio->months()->orderByDesc('to_date')->get(),
            'snapshots' => $portfolio->kind === Portfolio::KIND_LIVE ? BrokerSnapshot::where('scope', Portfolio::KIND_LIVE)->orderByDesc('date')->orderByDesc('id')->limit(30)->get() : collect(),
            'summary' => [
                'trades' => $closed->count(),
                'wins' => $closed->where('pnl', '>', 0)->count(),
                'pnl' => $closed->sum('pnl'),
            ],
            'status_labels' => PlannedOrder::STATUS_LABELS,
        ];
    }
}

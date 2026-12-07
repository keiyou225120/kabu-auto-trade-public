<?php

namespace App\Http\Controllers;

use App\Models\BrokerSnapshot;
use App\Models\DailyRun;
use App\Models\Notification;
use App\Models\Portfolio;
use App\Services\Broker\Brokers;
use App\Services\Trading\PortfolioWatch;
use App\Services\Trading\TradingOverview;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

/**
 * 自動運用のダッシュボードと帳簿（docs/06 §7）。アプリの最初の画面
 */
class TradingController extends Controller
{
    public function __construct(private readonly TradingOverview $overview, private readonly PortfolioWatch $watch) {}

    public function index(Request $request, Brokers $brokers): View
    {
        // 本番と、作り物の証券会社を相手にする運用（試運転・確かめ）は混ぜず、切り替えて出す（2026-11-13・11-24 利用者の依頼）
        $test = $request->boolean('test');
        $portfolios = Portfolio::where('kind', $test ? '!=' : '=', Portfolio::KIND_LIVE)->orderBy('id')->get();
        $live = Portfolio::where('kind', Portfolio::KIND_LIVE)->get();
        $broker = $brokers->live();

        return view('trading.index', [
            'test' => $test,
            'cards' => $portfolios->map(fn ($p) => $this->overview->card($p))->all(),
            // 本物の証券会社の様子だけを出す（API パスワードが未設定なら「未設定」。口座の目安・突き合わせも出さない）
            'broker' => ['unset' => ! $brokers->liveConfigured(), 'available' => $brokers->liveConfigured() && $broker->isAvailable()],
            'snapshot' => $brokers->liveConfigured() ? BrokerSnapshot::where('scope', Portfolio::KIND_LIVE)->orderByDesc('date')->orderByDesc('id')->first() : null,
            'totals' => $this->totals($live),
            'api' => $this->watch->apiUsage(now()->toDateString(), notify: false),
            'notifications' => Notification::with('portfolio')->unread()->orderByDesc('id')->limit(5)->get(),
            // 毎日の自動実行（docs/06 §8）：今日の夕方・朝・取り込みの様子と、スケジューラが動いているか
            'runs' => DailyRun::where('run_date', '>=', now()->subDays(4)->toDateString())->orderByDesc('run_date')->get()->groupBy('kind')->map->first(),
            'schedulerTick' => Cache::get('scheduler-last-tick'),
            'hasLive' => Portfolio::where('kind', Portfolio::KIND_LIVE)->exists(),
        ]);
    }

    /** 口座の目安と比べる本番の運用額の合計 */
    private function totals($portfolios): array
    {
        return [
            'capital' => $portfolios->sum('capital'),
            'value' => $portfolios->sum(fn ($p) => (float) ($p->daily()->orderByDesc('date')->value('value') ?? $p->capital)),
            'count' => $portfolios->count(),
        ];
    }

    /** 運用の詳細：グラフ・持ち株・注文予定 */
    public function show(Portfolio $portfolio): View
    {
        return view('trading.show', ['c' => $this->overview->card($portfolio)]);
    }

    public function ledger(Portfolio $portfolio): View
    {
        return view('trading.ledger', ['portfolio' => $portfolio] + $this->overview->ledger($portfolio));
    }

    /** 手で約定した日を記録する（API の利用条件の日数をここから数え直す） */
    public function manualFill(Request $request): RedirectResponse
    {
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today']], [], ['date' => '手で約定した日']);
        $this->watch->recordManualFill($data['date']);

        return back()->with('success', '手で約定した日（'.str_replace('-', '/', $data['date']).'）を記録しました。API の利用条件の日数は、この日から数えます。');
    }
}

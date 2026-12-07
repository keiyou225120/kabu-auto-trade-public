<?php

namespace App\Http\Controllers;

use App\Http\Requests\PortfolioRequest;
use App\Models\Portfolio;
use App\Models\SimulationCondition;
use App\Services\Backtest\BacktestTarget;
use App\Services\Broker\Brokers;
use App\Services\Broker\FakeBrokerClient;
use App\Services\Trading\MonthlyReport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * 運用の設定（docs/06 §7・§9）：運用を作る（本番か試運転か）・売買ルールを選ぶ・停止／開始・CSV を書き出す。
 * 確かめ用の運用（replay・try-broker）はコマンドで作るので、ここでは変えない
 */
class PortfolioController extends Controller
{
    public function create(): View
    {
        return view('trading.portfolio_form', ['portfolio' => new Portfolio(['kind' => Portfolio::KIND_TRIAL, 'target' => BacktestTarget::markets(['0111'])])] + $this->choices());
    }

    public function store(PortfolioRequest $request, Brokers $brokers): RedirectResponse
    {
        $data = $request->validated();
        $portfolio = new Portfolio(['name' => $data['name'], 'kind' => $data['kind'], 'target' => BacktestTarget::markets($data['markets']), 'csv_auto' => (bool) ($data['csv_auto'] ?? false)]);
        $portfolio->useCondition(SimulationCondition::findOrFail($data['simulation_condition_id']));
        $portfolio->save();
        if ($portfolio->kind === Portfolio::KIND_TRIAL) {
            // 試運転の口座（作り物）に、運用額の約 2 倍を入れる（V2 要件書「口座には運用額の約 2 倍を置く」）
            $fake = $brokers->fake(FakeBrokerClient::ACCOUNT_TRIAL);
            $state = $fake->state();
            $fake->configure(['cash' => $state['cash'] + $portfolio->capital * 2, 'hold_per_buy' => max($state['hold_per_buy'], $portfolio->slot())]);
        }

        $unset = $portfolio->kind === Portfolio::KIND_LIVE && ! $brokers->liveConfigured() ? 'kabuステーションが未設定なので、設定するまで注文は送れません（判定はします）。' : '';

        return redirect()->route('trading.show', $portfolio)->with('success', "運用「{$portfolio->name}」を作りました。次の夕方の処理から判定します。{$unset}");
    }

    public function edit(Portfolio $portfolio): View
    {
        abort_unless(in_array($portfolio->kind, Portfolio::SCHEDULED_KINDS, true), 404);

        return view('trading.portfolio_form', ['portfolio' => $portfolio] + $this->choices());
    }

    public function update(PortfolioRequest $request, Portfolio $portfolio): RedirectResponse
    {
        abort_unless(in_array($portfolio->kind, Portfolio::SCHEDULED_KINDS, true), 404);
        $data = $request->validated();
        $portfolio->fill(['name' => $data['name'], 'target' => BacktestTarget::markets($data['markets']), 'csv_auto' => (bool) ($data['csv_auto'] ?? false)]);
        $message = '運用の設定を保存しました。';
        if ((int) $data['simulation_condition_id'] !== $portfolio->simulation_condition_id) {
            // 売買ルールを差し替えたら、新しい写しを取り、最大 DD の最高値を数え直す（V2 要件書「お金の扱い」）
            $portfolio->useCondition(SimulationCondition::findOrFail($data['simulation_condition_id']));
            $message .= '売買ルールを差し替えたので、最大 DD の最高値を数え直します。持ち株は、次の判断の日から新しいルールで判定します。';
        }
        $portfolio->save();

        return redirect()->route('trading.show', $portfolio)->with('success', $message);
    }

    /**
     * 停止／開始（トグル）。停止中は売りを続け、新規の買いだけ止める。
     * 最大 DD で止まっていたのを開始するときは、最後の評価額を新しい最高値にして最大 DD を数え直す（2026-11-13 利用者決定）
     */
    public function toggle(Portfolio $portfolio): RedirectResponse
    {
        abort_unless(in_array($portfolio->kind, Portfolio::SCHEDULED_KINDS, true), 404);
        if (! $portfolio->isStopped()) {
            $portfolio->stop(Portfolio::STOP_MANUAL, now()->toDateString());

            return redirect()->route('trading.show', $portfolio)->with('success', "「{$portfolio->name}」を停止中にしました。売りは続け、新規の買いだけ止めます。");
        }
        $reset = $portfolio->stop_reason === Portfolio::STOP_DRAWDOWN ? ['dd_peak' => $portfolio->daily()->orderByDesc('date')->value('value'), 'dd_reset_on' => now()->toDateString()] : [];
        $portfolio->forceFill(['status' => Portfolio::STATUS_ACTIVE, 'stop_reason' => null, 'stopped_on' => null] + $reset)->save();

        return redirect()->route('trading.show', $portfolio)->with('success', "「{$portfolio->name}」を開始しました。次の判断の日から買います。".($reset === [] ? '' : '最大 DD は今の評価額から数え直します。'));
    }

    /**
     * 運用を削除する（2026-11-24 利用者の依頼）。停止中の運用だけ。帳簿（持ち株・注文予定・日ごとの評価・お知らせ・判断・月ごと）も一緒に消える。
     * 本番の運用で持ち株が残っているときは消さない（証券会社に株が残ったまま帳簿が消えると、突き合わせが合わなくなる）
     */
    public function destroy(Portfolio $portfolio): RedirectResponse
    {
        if (! $portfolio->isStopped()) {
            return back()->with('error', '削除できるのは停止中の運用だけです。先に「停止」してください。');
        }
        if ($portfolio->kind === Portfolio::KIND_LIVE && $portfolio->openPositions()->exists()) {
            return back()->with('error', '本番の運用に持ち株が残っているので削除できません。売り終えてから削除してください。');
        }
        $name = $portfolio->name;
        $test = $portfolio->isTest();
        $portfolio->delete();

        return redirect()->route('trading.index', ['test' => $test ? 1 : null])->with('success', "運用「{$name}」を削除しました。");
    }

    /**
     * CSV（月ごと・判断・予定・約定の 4 つを zip にまとめて）を書き出す。任意の日を選べる（2026-11-24 利用者の依頼）：
     * その日までの月ごとの成績、その日か直前の判断の日の判断、そこからその日までの予定・約定。空なら最後に評価した日
     */
    public function report(Request $request, Portfolio $portfolio): BinaryFileResponse|RedirectResponse
    {
        $data = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']], [], ['date' => '日']);
        $date = $data['date'] ?? $portfolio->daily()->max('date');
        if ($date === null || ! $portfolio->decisions()->where('date', '<=', $date)->exists()) {
            return back()->with('error', 'その日までに判断がまだありません。');
        }
        $dir = storage_path('app/tmp/report-'.uniqid());
        $files = app(MonthlyReport::class)->write($portfolio, $date, $dir);
        $zip = new \ZipArchive;
        $path = "{$dir}.zip";
        $zip->open($path, \ZipArchive::CREATE);
        foreach ($files as $f) {
            $zip->addFile($f, basename($f));
        }
        $zip->close();
        array_map('unlink', $files);
        rmdir($dir);

        return response()->download($path, "portfolio{$portfolio->id}_{$date}.zip")->deleteFileAfterSend();
    }

    private function choices(): array
    {
        return ['conditions' => SimulationCondition::orderByDesc('id')->get(['id', 'name', 'capital', 'target_holdings']), 'markets' => SimulationCondition::MARKETS];
    }
}

<?php

namespace App\Services\Trading;

use App\Domain\Trading\ApiUsageWatch;
use App\Models\AppSetting;
use App\Models\BrokerSnapshot;
use App\Models\Notification;
use App\Models\PlannedOrder;
use App\Models\Portfolio;
use App\Services\Broker\BrokerOrderRejected;

/**
 * 見張り（docs/06 §7）。夕方の判定・送信・取り込みの結果を見て、アプリ内のお知らせを作る。自動で止めるのは最大 DD だけ（ConditionDecision）。見直しの合図は MonthlyReport
 */
final class PortfolioWatch
{
    public function __construct(private readonly Notifier $notifier = new Notifier) {}

    /**
     * 夕方の判定のあと（2026-11-24）：最大 DD で停止中にした日・保有数を超えている（売りが売れずに買いが入った）
     * 見直しの合図は月の最後の営業日に MonthlyReport が出す
     */
    public function afterConditionDecision(Portfolio $portfolio, string $date): void
    {
        $this->ddStop($portfolio, $date);
        $held = $portfolio->openPositions()->count();
        if ($held > $portfolio->holdings) {
            $this->notifier->notify("over_holdings:{$portfolio->id}:{$date}", 'over_holdings', Notification::LEVEL_WARN,
                "{$portfolio->name}：保有数を超えています（{$held} 銘柄／保有数 {$portfolio->holdings}）",
                '売れなかった売りを出し直している間は、保有数を超えることがあります。売れれば元に戻ります。', $portfolio, $date);
        }
    }

    /** 最大 DD で停止中にした日のお知らせ */
    private function ddStop(Portfolio $portfolio, string $date): void
    {
        if ($portfolio->isStopped() && $portfolio->stop_reason === Portfolio::STOP_DRAWDOWN && $portfolio->stopped_on === $date) {
            $this->notifier->notify("dd_stop:{$portfolio->id}:{$date}", 'dd_stop', Notification::LEVEL_DANGER,
                Notifier::level(3)."{$portfolio->name}：最大 DD が ".Portfolio::MAX_DRAWDOWN_PCT.'% に達したので、停止中にしました',
                '売りは続け、新規の買いだけ止めます。再開は運用の画面の「開始」から行います。', $portfolio, $date);
        }
    }

    /** 送信のあと：弾かれた注文・ログインしていなくて送れていない予定・見送り */
    public function afterSend(Portfolio $portfolio, array $result): void
    {
        $date = $portfolio->last_decision_on;
        if ($date === null) {
            return; // まだ一度も判定していない運用は、送る予定がない（朝の送信が落ちた。2026-11-20）
        }
        foreach ($portfolio->plannedOrders()->where('status', PlannedOrder::STATUS_ERROR)->where('decision_date', '>=', $date)->get() as $o) {
            $funds = str_contains((string) $o->error_message, '（コード '.BrokerOrderRejected::INSUFFICIENT_FUNDS.'）');
            $this->notifier->notify("order_error:{$o->id}", 'order_error', Notification::LEVEL_WARN,
                "{$portfolio->name}：".substr($o->code, 0, 4).' の'.($o->side === 'buy' ? '買い' : '売り').'注文が弾かれました',
                $o->error_message.($funds ? '　口座のお金（買付余力）を確かめてください。' : '').($o->side === 'buy' ? '　この買いは見送ります（次点は買いません）。' : '　翌朝もう一度送ります。それでも売れなければ、次の営業日の夕方に出し直します。'),
                $portfolio, $o->decision_date);
        }
        if ($result['waiting'] > 0 && str_contains((string) $result['message'], 'ログイン')) {
            $this->notifier->notify("not_sent:{$portfolio->id}:{$date}", 'not_sent', Notification::LEVEL_INFO,
                "{$portfolio->name}：注文予定 {$result['waiting']} 件をまだ送れていません",
                'kabuステーションにログインしていません。'.config('services.kabu.send_deadline').' までにログインすれば送ります。', $portfolio, $date);
        }
        $skipped = $portfolio->plannedOrders()->where('status', PlannedOrder::STATUS_SKIPPED)->where('decision_date', $date)
            ->where('error_message', 'like', '締め切り%')->count();
        if ($skipped > 0) {
            $this->notifier->notify("skipped:{$portfolio->id}:{$date}", 'skipped', Notification::LEVEL_WARN,
                "{$portfolio->name}：締め切りまでに送れなかった注文予定 {$skipped} 件を見送りました",
                '買いは見送り、売りは次の営業日にもう一度出します。', $portfolio, $date);
        }
    }

    /** 取り込み・突き合わせのあと：合わなかった差と、帳簿を直したこと */
    public function afterReconcile(BrokerSnapshot $snapshot, ?Portfolio $portfolio = null): void
    {
        $date = (string) $snapshot->date;
        $fixes = $snapshot->reconciliation['fixes'] ?? [];
        $left = array_filter($snapshot->reconciliation['diffs'] ?? [], fn ($d) => ! in_array($d['kind'], ['split', 'manual_sold'], true));
        $tag = $portfolio === null ? '' : "{$portfolio->id}:";
        // 作り物の口座（試運転・try-broker）の突き合わせは【テスト】と分かるように、鍵も分ける
        $test = $snapshot->scope !== Portfolio::KIND_LIVE;
        $tag = $test && $portfolio === null ? "{$snapshot->scope}:" : $tag;
        if ($left !== []) {
            $label = ['not_in_ledger' => '帳簿にない（手で買った？）', 'quantity' => '株数が違う', 'split' => '株式分割らしいが直せなかった'];
            $this->notifier->notify("reconcile:{$tag}{$date}", 'reconcile', Notification::LEVEL_WARN,
                '帳簿と証券会社の持ち株が合いません（'.count($left).' 銘柄）',
                implode("\n", array_map(fn ($d) => "{$d['symbol']}：{$label[$d['kind']]}（帳簿 {$d['ledger']} 株／証券会社 {$d['broker']} 株）", $left)), $portfolio, $date, $test);
        }
        if ($fixes !== []) {
            $this->notifier->notify("fixed:{$tag}{$date}", 'fixed', Notification::LEVEL_INFO,
                '突き合わせで帳簿を直しました（'.count($fixes).' 銘柄）', implode("\n", $fixes), $portfolio, $date, $test);
        }
    }

    /**
     * API の利用条件：本番の運用の最後の約定・手で約定した日・（まだ約定がなければ）運用を作った日の新しい方から数える
     *
     * @return array{since: ?string, days: ?int, level: ?string}
     */
    public function apiUsage(string $today, bool $notify = true): array
    {
        $live = Portfolio::where('kind', Portfolio::KIND_LIVE)->get();
        if ($live->isEmpty()) {
            return ['since' => null, 'days' => null, 'level' => null];
        }
        $lastFill = $live->max('last_fill_on');
        $check = ApiUsageWatch::check([$lastFill ?? $live->min(fn ($p) => $p->created_at->toDateString()), AppSetting::read(AppSetting::MANUAL_FILL_ON)], $today);
        if ($notify && $check['level'] !== null) {
            $limit = $check['level'] === 'danger' ? ApiUsageWatch::DANGER_DAYS : ApiUsageWatch::WARN_DAYS;
            $this->notifier->notify("api_usage:{$limit}:{$check['since']}", 'api_usage', $check['level'] === 'danger' ? Notification::LEVEL_DANGER : Notification::LEVEL_WARN,
                "最後の約定から {$check['days']} 日たちました（API の利用条件：直近約 3 か月に約定 1 回以上）",
                'アプリの売買がしばらくないときは、kabuステーションで手で 1 回約定させ、ダッシュボードの「手で約定した日を記録」に日付を入れてください。', null, $today);
        }

        return $check;
    }

    /** 手で約定した日を記録する。出ていた API の利用条件のお知らせは読んだことにする */
    public function recordManualFill(string $date): void
    {
        AppSetting::put(AppSetting::MANUAL_FILL_ON, $date);
        Notification::where('kind', 'api_usage')->whereNull('read_at')->update(['read_at' => now()]);
    }
}

<?php

namespace App\Services\Trading;

use App\Models\DailyRun;
use App\Models\Notification;
use App\Models\Portfolio;
use App\Services\Broker\Brokers;
use Carbon\CarbonInterface;

/**
 * 朝の送信と、寄付のあとの取り込み（docs/06 §8）。取り込み・突き合わせは本番の運用（kind＝live）だけ（試運転は夕方）
 */
final class MorningRun
{
    public function __construct(private readonly Brokers $brokers, private readonly PortfolioWatch $watch = new PortfolioWatch) {}

    /** 朝：送れていない予定を送る。締め切りを過ぎた予定は見送りにする（OrderSender） */
    public function send(CarbonInterface $now): string
    {
        $totals = ['sent' => 0, 'rejected' => 0, 'skipped' => 0, 'waiting' => 0];
        // 試運転は夕方に作り物へ送り終えているが、送れていない予定があれば同じ決まりで送る
        foreach ($this->scheduled(Portfolio::SCHEDULED_KINDS) as $p) {
            ConditionDecision::requeueRejectedSells($p); // 前の晩に弾かれた売りは、朝にもう一度送る（1 回だけ）
            $result = (new OrderSender($this->brokers->for($p)))->send($p, $now);
            $this->watch->afterSend($p->refresh(), $result);
            foreach ($totals as $k => $v) {
                $totals[$k] += $result[$k];
            }
        }
        DailyRun::updateOrCreate(['run_date' => $now->toDateString(), 'kind' => DailyRun::KIND_MORNING],
            ['status' => 'completed', 'finished_at' => $now, 'summary' => $totals, 'message' => $this->line($totals)]);

        return $this->line($totals);
    }

    /** 寄付のあと：約定の取り込み・突き合わせ・見張り。ログインしていなければ次の回にやり直す */
    public function import(CarbonInterface $now): string
    {
        $date = $now->toDateString();
        $run = DailyRun::firstOrCreate(['run_date' => $date, 'kind' => DailyRun::KIND_IMPORT], ['status' => 'running', 'started_at' => $now]);
        if ($run->status !== 'running') {
            return "今日の取り込みは終わっています（{$run->message}）";
        }
        $broker = $this->brokers->live();
        if (! $broker->isAvailable()) {
            if ($now->format('H:i') >= config('trading.import_end')) {
                $run->forceFill(['status' => 'failed', 'message' => 'ログインしていないので取り込めませんでした', 'finished_at' => $now])->save();
                (new Notifier)->notify("daily_run:import:{$date}", 'daily_run', Notification::LEVEL_WARN, "約定の取り込みができませんでした（{$date}）",
                    config('trading.import_end').' までに kabuステーションにログインしていませんでした。次の取り込みのときに、まとめて取り込みます。', null, $date);

                return 'ログインしていないので取り込めませんでした';
            }

            return 'kabuステーションにログインしていないので、あとでもう一度取り込みます';
        }

        // 本番だけ（試運転は夕方に、作り物の寄付を再現してから取り込む）
        $importer = new OrderImporter($broker);
        $counts = ['filled' => 0, 'partial' => 0, 'not_filled' => 0, 'waiting' => 0];
        foreach ($this->scheduled([Portfolio::KIND_LIVE]) as $p) {
            foreach ($importer->importOrders($p, $date) as $k => $v) {
                $counts[$k] += $v;
            }
        }
        $snapshot = $importer->reconcile($date);
        $this->watch->afterReconcile($snapshot);
        $this->watch->apiUsage($date);
        $message = "約定 {$counts['filled']} 件・一部約定 {$counts['partial']} 件・約定せず {$counts['not_filled']} 件、突き合わせ".($snapshot->matched ? 'は合っています' : 'が合いません');
        $run->forceFill(['status' => 'completed', 'message' => $message, 'summary' => $counts + ['snapshot_id' => $snapshot->id], 'finished_at' => $now])->save();

        return $message;
    }

    /** 毎日の流れで回す運用（停止中も、売りは続けるので入れる） */
    private function scheduled(array $kinds)
    {
        return Portfolio::whereIn('kind', $kinds)->whereIn('status', [Portfolio::STATUS_ACTIVE, Portfolio::STATUS_STOPPED])->orderBy('id')->get();
    }

    private function line(array $t): string
    {
        return "送った {$t['sent']} 件・弾かれた {$t['rejected']} 件・見送り {$t['skipped']} 件・ログイン待ち {$t['waiting']} 件";
    }
}

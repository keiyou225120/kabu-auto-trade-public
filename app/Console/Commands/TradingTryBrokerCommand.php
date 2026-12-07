<?php

namespace App\Console\Commands;

use App\Models\FetchDate;
use App\Models\Portfolio;
use App\Models\SimulationCondition;
use App\Services\Backtest\BacktestTarget;
use App\Services\Broker\Brokers;
use App\Services\Broker\FakeBrokerClient;
use App\Services\Trading\BacktestComparison;
use App\Services\Trading\ConditionDecision;
use App\Services\Trading\OrderImporter;
use App\Services\Trading\OrderSender;
use App\Services\Trading\PortfolioWatch;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * 作り物の証券会社で、売買ルールの毎日の流れを証券会社とのやり取りまで通して試す（docs/06 §6.4・§9）。
 * 過去の日付を順に「朝の送信 → 寄付（作り物が始値で約定）→ 取り込み・突き合わせ → 夕方の判定 → 送信」と回し、
 * --compare を付けると、同じ売買ルールのバックテスト結果と日ごとの評価額・売買が一致するかを比べる。
 * 相手はいつも作り物の証券会社の check 口座（本番・試運転の口座には触らない）。手順で回す版は 2026-11-24 に外した
 */
class TradingTryBrokerCommand extends Command
{
    protected $signature = 'trading:try-broker
        {--from=2026-01-01 : 始める日}
        {--to=2026-03-31 : 終わる日}
        {--reject=* : その日の夕方の送信で弾かせる銘柄（例 2026-02-10:7203。4 桁コード）}
        {--logout=* : その日の夕方はログインしていないことにする（例 2026-02-12）}
        {--manual-sell=* : その日の寄付のあと、手で売ったことにする銘柄（例 2026-03-02:7203）}
        {--no-fill=* : その日の寄付で、注文が寄らない（約定しない）ことにする銘柄（例 2026-03-02:7203）}
        {--condition= : 売買ルールの ID}
        {--markets=0111 : 対象の市場（カンマ区切り）}
        {--compare= : 比べるバックテスト結果の ID}';

    protected $description = '作り物の証券会社で、送信・取り込み・突き合わせまで通して過去の日付を回す';

    public function handle(Brokers $brokers): int
    {
        if ($this->option('condition') === null) {
            $this->error('--condition（売買ルールの ID）を指定してください');

            return self::FAILURE;
        }
        ini_set('memory_limit', '1536M');

        return $this->runCondition($brokers->fake(FakeBrokerClient::ACCOUNT_CHECK));
    }

    /** 売買ルールで回す（docs/06 §9）。判定は ConditionDecision */
    private function runCondition(FakeBrokerClient $broker): int
    {
        $condition = SimulationCondition::findOrFail((int) $this->option('condition'));
        [$from, $to] = [$this->option('from'), $this->option('to')];
        $name = "試し（作り物の証券会社）{$condition->name} {$from}〜{$to}";
        Portfolio::where('name', $name)->delete();
        $portfolio = new Portfolio(['name' => $name, 'kind' => Portfolio::KIND_CHECK, 'target' => BacktestTarget::markets(explode(',', (string) $this->option('markets')))]);
        $portfolio->useCondition($condition);
        $portfolio->save();
        $broker->reset(cash: $portfolio->capital * 2, holdPerBuy: $portfolio->slot()); // 口座には運用額の約 2 倍を置く（V2 要件書）

        $decision = new ConditionDecision;
        $sender = new OrderSender($broker, 0);
        $importer = new OrderImporter($broker);
        $watch = new PortfolioWatch;
        $events = $this->events();
        $days = FetchDate::where('status', FetchDate::STATUS_DONE)->whereBetween('date', [$from, $to])->orderBy('date')->pluck('date')->map(fn ($d) => substr((string) $d, 0, 10))->all();
        $totals = ['sent' => 0, 'rejected' => 0, 'filled' => 0, 'mismatch_days' => 0, 'retries' => 0];
        $bar = $this->output->createProgressBar(count($days));
        foreach ($days as $d) {
            if (ConditionDecision::requeueRejectedSells($portfolio) > 0) {      // 8:00 朝の送信（前の晩に弾かれた売り）
                $sender->send($portfolio->refresh(), CarbonImmutable::parse("{$d} 08:00"));
            }
            $broker->configure(['partial' => array_fill_keys($events['no_fill'][$d] ?? [], 0)]);
            $broker->settle($d);                                              // 9:00 寄付（--no-fill の銘柄は寄らない）
            $broker->configure(['partial' => []]);
            foreach ($events['manual_sell'][$d] ?? [] as $symbol) {           //       （試し）手で売った
                $state = $broker->state();
                $broker->configure(['positions' => array_diff_key($state['positions'], [$symbol => 0])]);
            }
            $in = $importer->importOrders($portfolio, $d);                    // 9:30 取り込み
            $snapshot = $importer->reconcile($d, [Portfolio::KIND_CHECK], Portfolio::KIND_CHECK, [$portfolio->id]); // 突き合わせ
            $watch->afterReconcile($snapshot, $portfolio);
            $out = $decision->run($portfolio->refresh(), $d);                 // 夕方の判定
            $watch->afterConditionDecision($portfolio->refresh(), $d);
            $broker->configure(['available' => ! in_array($d, $events['logout'], true), 'rejects' => array_fill_keys($events['reject'][$d] ?? [], 11)]);
            $sent = $sender->send($portfolio->refresh(), CarbonImmutable::parse("{$d} 16:00")); // 引け後に送信
            $watch->afterSend($portfolio->refresh(), $sent);
            $broker->configure(['available' => true, 'rejects' => []]);
            $totals['sent'] += $sent['sent'];
            $totals['rejected'] += $sent['rejected'];
            $totals['filled'] += $in['filled'] + $in['partial'];
            $totals['mismatch_days'] += $snapshot->matched ? 0 : 1;
            $totals['retries'] += $out['retries'] ?? 0;
            $bar->advance();
        }
        $bar->finish();
        $broker->reset();
        $portfolio->refresh()->stop(Portfolio::STOP_FINISHED, end($days));
        $this->newLine();

        $ledger = $portfolio->daily()->orderBy('date')->pluck('value', 'date')->map(fn ($v) => (float) $v)->all();
        $last = end($days);
        $this->info("運用 {$portfolio->id}「{$name}」：{$days[0]}〜{$last} の ".count($days).' 営業日');
        $this->line("送った注文 {$totals['sent']} 件（弾かれた {$totals['rejected']} 件）、約定を取り込んだ {$totals['filled']} 件、売りの出し直し {$totals['retries']} 件、突き合わせが合わなかった日 {$totals['mismatch_days']} 日");
        $this->line(sprintf('帳簿の評価額 %s 円（利回り %.2f%%）', number_format($ledger[$last]), ($ledger[$last] / $portfolio->capital - 1) * 100));
        $this->line('お知らせ：'.$portfolio->notifications()->count().' 件（画面右上の「お知らせ」で見られます）');
        $matched = true;
        if ($this->option('compare') !== null) {
            $result = BacktestComparison::compare($portfolio, (int) $this->option('compare'));
            foreach ($result['lines'] as $line) {
                $this->line($line);
            }
            $matched = $result['matched'];
        }
        if ($events['any']) {
            $this->warn('例外を起こしたので、バックテストと一致しないのは正しい動きです');

            return self::SUCCESS;
        }

        return $matched && $totals['mismatch_days'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}

<?php

namespace App\Console\Commands;

use App\Models\FetchDate;
use App\Models\Portfolio;
use App\Models\SimulationCondition;
use App\Services\Backtest\BacktestTarget;
use App\Services\Trading\BacktestComparison;
use App\Services\Trading\ConditionDecision;
use App\Services\Trading\PaperFill;
use Illuminate\Console\Command;

/**
 * 過去の日付で、本番と同じ毎日の流れ（朝に約定 → 夕方に判定）を売買ルールで順に回す（docs/06 §5・§9）。
 * 約定は証券会社の代わりに DB の始値で行い（PaperFill）、確かめ用の運用（kind＝replay）の帳簿に記録する。
 * --compare を付けると、同じ売買ルールのバックテスト結果と、日ごとの評価額と売買が一致するかを比べる。
 * 手順（ルール生成のルール）で回す版は 2026-11-24 に外した（git のタグ rule-generation-last）
 */
class TradingReplayCommand extends Command
{
    protected $signature = 'trading:replay
        {--condition= : 売買ルールの ID}
        {--markets=0111 : 対象の市場（カンマ区切り）}
        {--from=2025-09-01 : 始める日}
        {--to=2026-06-30 : 終わる日}
        {--compare= : 比べるバックテスト結果の ID（日ごとの評価額と売買）}';

    protected $description = '過去の日付で売買ルールの毎日の判定と約定を回し、バックテスト結果と一致するか確かめる（DB の帳簿は確かめ用の運用に書く）';

    public function handle(): int
    {
        ini_set('memory_limit', '1536M');
        if ($this->option('condition') === null) {
            $this->error('--condition（売買ルールの ID）を指定してください');

            return self::FAILURE;
        }

        return $this->replayCondition();
    }

    /**
     * 売買ルールで回す（docs/06 §9）：朝に約定（DB の始値）→ 夕方に判定（ConditionDecision）を毎日回し、
     * バックテスト結果（--compare）と日ごとの評価額・売買（銘柄・買った日・売った日・株数）を比べる
     */
    private function replayCondition(): int
    {
        $condition = SimulationCondition::findOrFail((int) $this->option('condition'));
        [$from, $to] = [$this->option('from'), $this->option('to')];
        $name = "確かめ {$condition->name} {$from}〜{$to}";
        Portfolio::where('name', $name)->delete();
        $portfolio = new Portfolio(['name' => $name, 'kind' => Portfolio::KIND_REPLAY, 'target' => BacktestTarget::markets(explode(',', (string) $this->option('markets')))]);
        $portfolio->useCondition($condition);
        $portfolio->save();

        $fill = new PaperFill;
        $decision = new ConditionDecision;
        $days = FetchDate::where('status', FetchDate::STATUS_DONE)->whereBetween('date', [$from, $to])->orderBy('date')->pluck('date')->map(fn ($d) => substr((string) $d, 0, 10))->all();
        $bar = $this->output->createProgressBar(count($days));
        $started = microtime(true);
        foreach ($days as $d) {
            $fill->fill($portfolio, $d);
            $decision->run($portfolio->refresh(), $d);
            $bar->advance();
        }
        $bar->finish();
        $this->newLine();
        $portfolio->refresh()->stop(Portfolio::STOP_FINISHED, end($days));
        $ledger = $portfolio->daily()->orderBy('date')->pluck('value', 'date')->map(fn ($v) => (float) $v)->all();
        $last = end($days);
        $this->info("運用 {$portfolio->id}「{$name}」：{$days[0]}〜{$last} の ".count($days).' 営業日（'.round(microtime(true) - $started).' 秒）');
        $this->line(sprintf('帳簿の評価額 %s 円（利回り %.2f%%）', number_format($ledger[$last]), ($ledger[$last] / $portfolio->capital - 1) * 100));
        if ($this->option('compare') === null) {
            return self::SUCCESS;
        }

        $result = BacktestComparison::compare($portfolio, (int) $this->option('compare'));
        foreach ($result['lines'] as $line) {
            $this->line($line);
        }

        return $result['matched'] ? self::SUCCESS : self::FAILURE;
    }
}

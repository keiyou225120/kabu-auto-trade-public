<?php

namespace App\Console\Commands;

use App\Models\BacktestRun;
use App\Services\Backtest\BacktestResultPresenter;
use Illuminate\Console\Command;

/**
 * 利回りの列（backtest_runs.capital_used・return_rate）を足す前に完了した結果に、値を 1 回だけ埋める（2026-11-06）。
 * 計算は結果詳細と同じ（BacktestResultPresenter::returnSummary()）。埋まっている結果には触れないので、何度実行してもよい
 */
class FillReturnRatesCommand extends Command
{
    protected $signature = 'backtest:fill-return-rates';

    protected $description = '利回りが空の完了済みの結果に、使ったお金と利回りを計算して保存する';

    public function handle(BacktestResultPresenter $presenter): int
    {
        $query = BacktestRun::where('status', BacktestRun::STATUS_COMPLETED)->whereNull('return_rate');
        $total = $query->count();
        $this->info("{$total} 件の結果に利回りを埋めます");

        $bar = $this->output->createProgressBar($total);
        $query->orderBy('id')->each(function (BacktestRun $run) use ($presenter, $bar) {
            $run->forceFill($presenter->returnSummary($run))->save();
            $bar->advance();
        });
        $bar->finish();
        $this->newLine();

        return self::SUCCESS;
    }
}

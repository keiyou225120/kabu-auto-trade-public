<?php

namespace App\Console\Commands;

use App\Services\MarketData\FetchStartException;
use App\Services\MarketData\MetricsCoordinator;
use Illuminate\Console\Command;

/**
 * 事前計算の値（daily_metrics）をすべて作り直す（docs/03 §14）。データ管理画面の「計算し直す」と同じ処理を、この場で最後まで行う
 */
class BuildMetricsCommand extends Command
{
    protected $signature = 'metrics:build';

    protected $description = '事前計算の値（銘柄×営業日ごとの MA・上昇率・買った場合の結果など）をすべて作り直す';

    public function handle(MetricsCoordinator $coordinator): int
    {
        $started = microtime(true);
        try {
            $run = $coordinator->start(sync: true);
        } catch (FetchStartException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($run->status !== 'completed') {
            $this->error($run->error_message ?? '計算に失敗しました');

            return self::FAILURE;
        }
        $this->info(number_format($run->total_stocks).' 銘柄・'.number_format($run->row_count).' 行を計算しました（'.round(microtime(true) - $started).' 秒）');

        return self::SUCCESS;
    }
}

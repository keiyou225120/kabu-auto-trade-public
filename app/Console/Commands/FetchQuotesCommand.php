<?php

namespace App\Console\Commands;

use App\Services\MarketData\FetchCoordinator;
use App\Services\MarketData\FetchStartException;
use Illuminate\Console\Command;

/**
 * データ取得を開始する（ダッシュボードの「未取得データを取得」ボタンと同じ処理）
 */
class FetchQuotesCommand extends Command
{
    protected $signature = 'jquants:fetch';

    protected $description = '未取得の日足データの取得を開始する（キューワーカーが必要）';

    public function handle(FetchCoordinator $coordinator): int
    {
        try {
            $run = $coordinator->start();
        } catch (FetchStartException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("データ取得を開始しました（実行ID: {$run->id}）");
        if (config('services.jquants.fake')) {
            $this->line('※ フェイクモード（ダミーデータ）で動いています');
        }
        $this->line('進捗は php artisan jquants:status で確認できます。キューワーカー（queue:work）が動いている必要があります。');

        return self::SUCCESS;
    }
}

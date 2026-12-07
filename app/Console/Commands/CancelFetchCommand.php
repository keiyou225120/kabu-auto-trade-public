<?php

namespace App\Console\Commands;

use App\Services\MarketData\FetchCoordinator;
use Illuminate\Console\Command;

/**
 * 実行中のデータ取得を中止する（ダッシュボードの「中止」ボタンと同じ処理）
 */
class CancelFetchCommand extends Command
{
    protected $signature = 'jquants:cancel';

    protected $description = '実行中のデータ取得を中止する（取得済みの日付は残る）';

    public function handle(FetchCoordinator $coordinator): int
    {
        if (! $coordinator->cancel()) {
            $this->warn('実行中のデータ取得はありません');

            return self::SUCCESS;
        }

        $this->info('中止を要求しました。日付の区切りで停止します。取得済みの日付は残ります。');

        return self::SUCCESS;
    }
}

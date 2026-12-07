<?php

namespace App\Console\Commands;

use App\Models\FetchDate;
use App\Services\MarketData\FetchCoordinator;
use App\Services\MarketData\FetchStatusSummary;
use Illuminate\Console\Command;

/**
 * 取得状況を表示する。数え方はダッシュボードと同じ（FetchStatusSummary）
 */
class FetchStatusCommand extends Command
{
    protected $signature = 'jquants:status';

    protected $description = 'データ取得の状況と直近の実行結果を表示する';

    public function handle(FetchCoordinator $coordinator, FetchStatusSummary $summary): int
    {
        $coordinator->recoverStaleRuns();
        $status = $summary->current();

        $range = $status['range'];
        $this->line("取得可能期間: {$range['from']} 〜 {$range['to']}".($range['estimated'] ? '（見込み）' : ''));
        $this->table(['状態', '日数'], [
            ['取得済み', $status['counts']['done']],
            ['未取得', $status['counts']['unfetched']],
            ['失敗', $status['counts']['failed']],
            ['休場日', FetchDate::where('status', FetchDate::STATUS_HOLIDAY)->count()],
        ]);

        $this->line('最終取得成功日: '.($status['last_success_date'] ?? '-'));

        $run = $status['run'];
        if ($run === null) {
            $this->line('処理状態: 未実行');

            return self::SUCCESS;
        }

        $this->newLine();
        $this->line("直近の実行（ID: {$run['id']}）: {$run['status_label']}");
        $this->line("進捗: {$run['processed_days']} / {$run['target_days']} 日（失敗 {$run['failed_days']} 日）".($run['processing_date'] ? "　処理中: {$run['processing_date']}" : ''));
        $this->line("件数: 取得 {$run['fetched_count']} ／ 登録 {$run['inserted_count']} ／ 更新 {$run['updated_count']}");
        if ($run['retry_message']) {
            $this->warn('再試行中: '.$run['retry_message']);
        }
        if ($run['error_message']) {
            $this->error('エラー: '.$run['error_message']);
        }

        if ($status['failed_dates'] !== []) {
            $this->newLine();
            $this->line('失敗した日付（同じコマンドで再取得できます）:');
            $this->table(['日付', 'エラー概要'], array_map(fn ($d) => [$d['date'], $d['error_message']], $status['failed_dates']));
        }

        return self::SUCCESS;
    }
}

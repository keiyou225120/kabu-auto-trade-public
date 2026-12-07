<?php

namespace App\Console\Commands;

use App\Models\FetchRun;
use App\Services\MarketData\ReferenceDataImporter;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * TOPIX の日足と財務情報のサマリーを取り込む（2026-11-20）。毎晩のデータ取得でも増えた分は入るので、
 * ふだんは使わない。初回に --full で全期間（今日から 5 年前まで）を入れる。
 * 財務サマリーは 1 日 1 回問い合わせるので、全期間は約 1,830 回（1.2 秒間隔で 40 分弱）。途中で止まっても打ち直せば重複しない
 */
class ReferenceDataCommand extends Command
{
    protected $signature = 'reference:fetch
        {--full : 財務サマリーを取れる一番古い日から取る（ないと、最後の開示日の少し前から）}
        {--from= : 財務サマリーをこの日から取る（Y-m-d。途中から取り直すとき）}';

    protected $description = 'TOPIX の日足と財務情報のサマリーを取り込む（初回は --full）';

    public function handle(ReferenceDataImporter $importer): int
    {
        if (FetchRun::where('status', FetchRun::STATUS_RUNNING)->exists()) {
            $this->error('データ取得中です。終わってから実行してください');

            return self::FAILURE;
        }
        $lock = Cache::lock('reference-data', 7200);
        if (! $lock->get()) {
            $this->error('同じ取り込みが動いています');

            return self::FAILURE;
        }
        try {
            $today = CarbonImmutable::today('Asia/Tokyo');
            $this->info('TOPIX：'.$importer->importTopix($today).' 日分を取り込みました');

            $last = DB::table('fins_summaries')->max('disc_date');
            $from = match (true) {
                $this->option('from') !== null => CarbonImmutable::parse($this->option('from')),
                $this->option('full') || $last === null => $importer->earliest($today),
                default => CarbonImmutable::parse($last)->subDays(ReferenceDataImporter::FINS_OVERLAP_DAYS),
            };
            $bar = $this->output->createProgressBar((int) $from->diffInDays($today) + 1);
            $bar->setFormat(' %current%/%max% 日 [%bar%] %message%');
            $bar->setMessage($from->toDateString());
            $count = $importer->importFins($from, $today, function (string $date) use ($bar) {
                $bar->setMessage($date);
                $bar->advance();
            });
            $bar->finish();
            $this->newLine();
            $this->info("財務サマリー：{$from->toDateString()} から {$today->toDateString()} まで、{$count} 件を取り込みました");
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Models\FetchDate;
use App\Models\FetchRun;
use App\Services\JQuants\Exceptions\BadRequestException;
use App\Services\MarketData\StockHistoryImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * 過去の営業日の銘柄一覧（その日の市場区分つき）を古い順に取り込み、区分の履歴を作る（2026-11-18、検証データの偏りを直す）。
 * 取り込む日は、日足を取得済みの営業日（fetch_dates が done）のうち、まだ取り込んでいない日。1 日 1 回 J-Quants に問い合わせる。
 * --rebuild で区分の履歴を最初から作り直す（取り込みはどの順番でも正しく区間を作るが、欠けた区間を直すときに使う。2026-11-26）
 */
class StockHistoryCommand extends Command
{
    protected $signature = 'stocks:history
        {--limit=0 : 取り込む日数の上限（0 は全部）}
        {--rebuild : 区分の履歴を作り直す（取り込んだ記録を消して、日足を取得済みのすべての営業日をもう一度古い順に取り込む）}';

    protected $description = '過去の営業日の銘柄一覧を取り込み、市場区分の履歴（stock_market_periods）と上場廃止の銘柄を入れる';

    public function handle(StockHistoryImporter $importer): int
    {
        if (FetchRun::where('status', FetchRun::STATUS_RUNNING)->exists()) {
            $this->error('データ取得中です。終わってから実行してください');

            return self::FAILURE;
        }
        $lock = Cache::lock('stocks-history', 7200);
        if (! $lock->get()) {
            $this->error('同じ取り込みが動いています');

            return self::FAILURE;
        }
        try {
            if ($this->option('rebuild')) {
                // 古い日を後から足して区間が欠けたとき（2026-11-26）などに、区分の履歴を最初から作り直す。stocks（上場廃止の銘柄）はそのまま
                DB::transaction(function () {
                    DB::table('stock_market_periods')->delete();
                    DB::table('stock_list_dates')->delete();
                });
                $this->info('区分の履歴を消しました。日足を取得済みのすべての営業日を、古い順に取り込み直します');
            }
            $dates = FetchDate::where('status', FetchDate::STATUS_DONE)
                ->whereNotIn('date', fn ($q) => $q->select('date')->from('stock_list_dates'))->orderBy('date')->pluck('date')->all();
            if ((int) $this->option('limit') > 0) {
                $dates = array_slice($dates, 0, (int) $this->option('limit'));
            }
            $interval = (float) config('services.jquants.request_interval_seconds');
            $skipped = [];
            $bar = $this->output->createProgressBar(count($dates));
            foreach ($dates as $date) {
                $started = microtime(true);
                try {
                    $importer->importDay($date);
                } catch (BadRequestException) {
                    // 取れる期間（過去 5 年）より前の日。その銘柄の最初の区間の区分をさかのぼって使う（事前計算の market_code）
                    $skipped[] = $date;
                }
                $bar->advance();
                $wait = $interval - (microtime(true) - $started);
                if ($wait > 0 && ! config('services.jquants.fake')) {
                    usleep((int) ($wait * 1_000_000)); // 流量の上限（ライトは 60 回／分）を守る
                }
            }
            $bar->finish();
            $this->newLine();
            $this->info((count($dates) - count($skipped)).' 日分を取り込みました'.($skipped === [] ? '' : '（取れる期間より前で取れなかった日：'.implode('・', $skipped).'）'));
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }
}

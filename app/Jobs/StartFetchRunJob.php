<?php

namespace App\Jobs;

use App\Models\FetchDate;
use App\Models\FetchRun;
use App\Services\JQuants\Exceptions\AuthenticationException;
use App\Services\JQuants\Exceptions\FetchCancelledException;
use App\Services\JQuants\JQuantsClientInterface;
use App\Services\MarketData\FetchCoordinator;
use App\Services\MarketData\FetchRange;
use App\Services\MarketData\ReferenceDataImporter;
use App\Services\MarketData\StockMasterUpdater;
use App\Services\MarketData\TradingCalendarSync;
use App\Services\Trading\TradingCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * データ取得の最初の準備（docs/01 §4 の 3〜4）
 *  1. 銘柄一覧を更新する
 *  2. 取得可能期間を決め、取引カレンダーから fetch_dates を用意する
 *  3. 未取得の日数を数え、最初の日付のジョブを投げる
 */
class StartFetchRunJob implements ShouldQueue
{
    use Queueable;

    /** 再試行の待ち（最大 300 秒 × 数回）を見込んだ 1 ジョブの制限時間 */
    public int $timeout = 900;

    /** ジョブ自体の自動再実行はしない（再試行はクライアント内で管理する） */
    public int $tries = 1;

    public function __construct(public readonly int $fetchRunId) {}

    public function handle(
        JQuantsClientInterface $client,
        StockMasterUpdater $stockMasterUpdater,
        TradingCalendarSync $calendarSync,
        ReferenceDataImporter $referenceImporter,
    ): void {
        $run = FetchRun::find($this->fetchRunId);
        if ($run === null || ! $run->isRunning()) {
            return;
        }

        $client->setObserver(new FetchRunObserver($run));

        try {
            $stocks = $client->listedStocks();
            $stockMasterUpdater->update($stocks, CarbonImmutable::now('Asia/Tokyo')->startOfDay());

            $range = FetchRange::current();
            $calendarSync->sync($range);
            // 取引カレンダーの先の日（月末だけ・週末だけの判断の日を決めるため。2026-11-24）。失敗しても続ける
            if (config('services.jquants.use_calendar')) {
                TradingCalendar::syncAhead($client);
            }
            // TOPIX と財務サマリーの増えた分（2026-11-20）。失敗しても日足の取得は続ける
            $referenceImporter->importRecent();

            $targetDays = FetchDate::whereBetween('date', [$range->from->toDateString(), $range->to->toDateString()])
                ->whereNotIn('status', [FetchDate::STATUS_DONE, FetchDate::STATUS_HOLIDAY])
                ->count();

            $run->forceFill([
                'range_from' => $range->from->toDateString(),
                'range_to' => $range->to->toDateString(),
                'target_days' => $targetDays,
                'heartbeat_at' => now(),
            ])->save();
        } catch (FetchCancelledException) {
            $run->finish(FetchRun::STATUS_CANCELLED);

            return;
        } catch (AuthenticationException $e) {
            $run->finish(FetchRun::STATUS_FAILED, $e->getMessage());

            return;
        } catch (Throwable $e) {
            Log::error('データ取得の準備に失敗しました', ['fetch_run_id' => $run->id, 'exception' => $e]);
            $run->finish(FetchRun::STATUS_FAILED, '銘柄情報・取引カレンダーの取得に失敗しました');

            return;
        } finally {
            $client->setObserver(null);
        }

        FetchDailyQuotesJob::dispatch($run->id);
    }

    /** タイムアウト等でジョブ自体が失敗した場合 */
    public function failed(?Throwable $exception): void
    {
        $run = FetchRun::find($this->fetchRunId);
        if ($run?->isRunning()) {
            FetchCoordinator::markRunInterrupted($run, '準備処理が異常終了しました');
        }
    }
}

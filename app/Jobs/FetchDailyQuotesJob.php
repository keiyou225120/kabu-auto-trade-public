<?php

namespace App\Jobs;

use App\Models\FetchDate;
use App\Models\FetchRun;
use App\Services\JQuants\Exceptions\AuthenticationException;
use App\Services\JQuants\Exceptions\BadRequestException;
use App\Services\JQuants\Exceptions\FetchCancelledException;
use App\Services\JQuants\Exceptions\JQuantsException;
use App\Services\JQuants\JQuantsClientInterface;
use App\Services\MarketData\DailyQuoteImporter;
use App\Services\MarketData\FetchCoordinator;
use App\Services\MarketData\FetchStartException;
use App\Services\MarketData\MetricsCoordinator;
use App\Services\MarketData\StockHistoryImporter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 1日分の日足を取得・保存し、終わったら次の日付の自分自身をキューに入れる（docs/01 §4 の 5〜8）。
 *
 * 全日付を1つのジョブにすると数時間動き続け、キューの制限時間とぶつかるため1日ずつに区切る。
 * 止まっても fetch_dates を見れば「次の未処理日」から再開できる。
 */
class FetchDailyQuotesJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 900;

    public int $tries = 1;

    /** この回数連続で失敗したら全体停止（docs/01 §6） */
    public const MAX_CONSECUTIVE_FAILURES = 3;

    /** 400 はこの回数連続で全体停止 */
    public const MAX_CONSECUTIVE_BAD_REQUESTS = 2;

    public function __construct(public readonly int $fetchRunId) {}

    public function handle(JQuantsClientInterface $client, DailyQuoteImporter $importer): void
    {
        $run = FetchRun::find($this->fetchRunId);
        if ($run === null || ! $run->isRunning()) {
            return;
        }

        if ($run->cancel_requested) {
            $run->finish(FetchRun::STATUS_CANCELLED);

            return;
        }

        $fetchDate = $this->nextDate($run);
        if ($fetchDate === null) {
            $run->finish($run->failed_days > 0 ? FetchRun::STATUS_PARTIAL_FAILED : FetchRun::STATUS_COMPLETED);
            // 取得が終わったら、事前計算の値のうち必要な行だけ計算し直す（docs/03 §14）。
            // 新しく入った・直された日足がなければ始めない。始められなければ（すでに計算中など）何もしない
            try {
                app(MetricsCoordinator::class)->startChanged();
            } catch (FetchStartException) {
            }

            return;
        }

        $date = $fetchDate->date;
        $fetchDate->forceFill([
            'status' => FetchDate::STATUS_PROCESSING,
            'fetch_run_id' => $run->id,
            'started_at' => now(),
            'finished_at' => null,
            'error_message' => null,
        ])->save();
        $run->forceFill(['processing_date' => $date, 'heartbeat_at' => now()])->save();

        $client->setObserver(new FetchRunObserver($run));

        try {
            $rows = $client->dailyQuotes($date);

            if ($rows === []) {
                $this->handleEmptyDay($run, $fetchDate);
            } else {
                $result = $importer->import($date, $rows);
                // その日の銘柄一覧（その日の市場区分）も取り込む。区分の履歴に使う（2026-11-18）
                app(StockHistoryImporter::class)->importDay($date);

                $fetchDate->forceFill([
                    'status' => FetchDate::STATUS_DONE,
                    'finished_at' => now(),
                    'fetched_count' => $result->fetchedCount,
                    'inserted_count' => $result->insertedCount,
                    'updated_count' => $result->updatedCount,
                ])->save();

                $run->forceFill([
                    'processed_days' => $run->processed_days + 1,
                    'consecutive_failures' => 0,
                    'fetched_count' => $run->fetched_count + $result->fetchedCount,
                    'inserted_count' => $run->inserted_count + $result->insertedCount,
                    'updated_count' => $run->updated_count + $result->updatedCount,
                    'retry_message' => null,
                    'heartbeat_at' => now(),
                ])->save();
            }
        } catch (FetchCancelledException) {
            // 途中の日は保存せず未取得に戻す
            $fetchDate->forceFill(['status' => FetchDate::STATUS_PENDING, 'started_at' => null])->save();
            $run->finish(FetchRun::STATUS_CANCELLED);

            return;
        } catch (AuthenticationException $e) {
            $this->markDateFailed($fetchDate, $e->getMessage());
            $this->countFailure($run);
            $run->finish(FetchRun::STATUS_FAILED, $e->getMessage());

            return;
        } catch (Throwable $e) {
            $message = $this->summarize($e);
            Log::error('日足の取得に失敗しました', ['fetch_run_id' => $run->id, 'date' => $date, 'exception' => $e]);

            $this->markDateFailed($fetchDate, $message);
            $this->countFailure($run);

            if ($stopReason = $this->stopReason($run, $e)) {
                $run->finish(FetchRun::STATUS_FAILED, $stopReason);

                return;
            }
        } finally {
            $client->setObserver(null);
        }

        // 中止要求が保存処理中に来ていたら、次へ進まずに止める
        if ($run->fresh()->cancel_requested) {
            $run->finish(FetchRun::STATUS_CANCELLED);

            return;
        }

        self::dispatch($run->id);
    }

    /** タイムアウト等でジョブ自体が失敗した場合 */
    public function failed(?Throwable $exception): void
    {
        $run = FetchRun::find($this->fetchRunId);
        if ($run?->isRunning()) {
            FetchCoordinator::markRunInterrupted($run, '取得処理が異常終了しました');
        }
    }

    /**
     * 取得可能期間内で次に処理する日付（古い順）。
     * この実行で既に失敗した日は、同じ実行の中では再処理しない（無限ループ防止）。
     */
    private function nextDate(FetchRun $run): ?FetchDate
    {
        return FetchDate::whereBetween('date', [$run->range_from, $run->range_to])
            ->where(function ($q) use ($run) {
                $q->where('status', FetchDate::STATUS_PENDING)
                    ->orWhere(fn ($q) => $q
                        ->whereIn('status', [FetchDate::STATUS_FAILED, FetchDate::STATUS_PROCESSING])
                        ->where(fn ($q) => $q->whereNull('fetch_run_id')->orWhere('fetch_run_id', '!=', $run->id)));
            })
            ->orderBy('date')
            ->first();
    }

    /**
     * 0 件の日の扱い。
     * カレンダー API を使っている場合は「営業日なのに 0 件」なので失敗にする（期間外やデータ未公開の可能性）。
     * カレンダー API を使っていない場合は休場日とみなす。
     */
    private function handleEmptyDay(FetchRun $run, FetchDate $fetchDate): void
    {
        if (! config('services.jquants.use_calendar')) {
            $fetchDate->forceFill(['status' => FetchDate::STATUS_HOLIDAY, 'finished_at' => now()])->save();
            $run->forceFill([
                'target_days' => max(0, $run->target_days - 1),
                'consecutive_failures' => 0,
                'retry_message' => null,
                'heartbeat_at' => now(),
            ])->save();

            return;
        }

        throw new EmptyDayException('営業日ですがデータが0件でした（取得可能期間外の可能性があります）');
    }

    private function markDateFailed(FetchDate $fetchDate, string $message): void
    {
        $fetchDate->forceFill([
            'status' => FetchDate::STATUS_FAILED,
            'finished_at' => now(),
            'error_message' => $message,
        ])->save();
    }

    private function countFailure(FetchRun $run): void
    {
        $run->forceFill([
            'processed_days' => $run->processed_days + 1,
            'failed_days' => $run->failed_days + 1,
            'consecutive_failures' => $run->consecutive_failures + 1,
            'retry_message' => null,
            'heartbeat_at' => now(),
        ])->save();
    }

    /** 全体停止する理由。続けてよければ null（docs/01 §6） */
    private function stopReason(FetchRun $run, Throwable $e): ?string
    {
        if ($e instanceof BadRequestException && $run->consecutive_failures >= self::MAX_CONSECUTIVE_BAD_REQUESTS) {
            return '不正なリクエストのエラーが続いたため停止しました';
        }

        if ($run->consecutive_failures >= self::MAX_CONSECUTIVE_FAILURES) {
            return self::MAX_CONSECUTIVE_FAILURES.'日連続で失敗したため停止しました';
        }

        return null;
    }

    /** 画面に出してよい短いエラー概要（詳細はログへ） */
    private function summarize(Throwable $e): string
    {
        return match (true) {
            $e instanceof JQuantsException, $e instanceof EmptyDayException => $e->getMessage(),
            $e instanceof QueryException => 'データベースへの保存に失敗しました',
            default => '予期しないエラーが発生しました',
        };
    }
}

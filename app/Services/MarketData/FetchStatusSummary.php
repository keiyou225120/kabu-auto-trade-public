<?php

namespace App\Services\MarketData;

use App\Models\FetchDate;
use App\Models\FetchRun;
use Carbon\CarbonInterface;

/**
 * ダッシュボードに出す取得状況をまとめる（docs/01 §8）。
 * 画面の最初の表示・ポーリングの JSON・jquants:status コマンドが同じ数え方になるよう、集計はここに集める。
 * 読み取りだけを行い、DB は変更しない。
 */
final class FetchStatusSummary
{
    public const STATUS_LABELS = [
        FetchRun::STATUS_RUNNING => '処理中',
        FetchRun::STATUS_COMPLETED => '完了',
        FetchRun::STATUS_PARTIAL_FAILED => '一部失敗',
        FetchRun::STATUS_FAILED => '失敗',
        FetchRun::STATUS_CANCELLED => '中止',
    ];

    /** 失敗日一覧に出す最大件数 */
    public const FAILED_DATES_LIMIT = 20;

    /** 未取得として数える状態（休場日は含めない） */
    private const UNFETCHED_STATUSES = [
        FetchDate::STATUS_PENDING,
        FetchDate::STATUS_FAILED,
        FetchDate::STATUS_PROCESSING,
    ];

    public function __construct(
        private readonly FetchCoordinator $coordinator,
        private readonly MarketDataJobGuard $guard,
    ) {}

    /**
     * 現在の状況。JSON にしてそのまま JS に渡せるよう、配列と文字列・数値だけで組み立てる
     *
     * @return array<string, mixed>
     */
    public function current(): array
    {
        $range = $this->range();
        $inRange = fn () => FetchDate::whereBetween('date', [$range['from'], $range['to']]);

        $latestRun = FetchRun::latest('id')->first();

        return [
            'api_key_configured' => $this->coordinator->isApiKeyConfigured(),
            // 取得中・バックテスト中（フェーズ6）など、新しく開始できない理由。開始できるなら null
            'busy_reason' => $this->guard->busyReason(),
            'range' => $range,
            'counts' => [
                'done' => $inRange()->where('status', FetchDate::STATUS_DONE)->count(),
                'unfetched' => $inRange()->whereIn('status', self::UNFETCHED_STATUSES)->count(),
                'failed' => $inRange()->where('status', FetchDate::STATUS_FAILED)->count(),
            ],
            'last_success_date' => FetchDate::where('status', FetchDate::STATUS_DONE)->max('date'),
            'run' => $latestRun ? $this->runToArray($latestRun) : null,
            'failed_dates' => $inRange()
                ->where('status', FetchDate::STATUS_FAILED)
                ->orderBy('date')
                ->limit(self::FAILED_DATES_LIMIT)
                ->get(['date', 'error_message'])
                ->map(fn (FetchDate $d) => ['date' => $d->date, 'error_message' => $d->error_message])
                ->all(),
        ];
    }

    /**
     * 取得可能期間。実行時に判定して保存した値のうち最新のものを使う。
     * 一度も実行していなければ、今日の日付から計算した「見込み」を返す
     *
     * @return array{from: string, to: string, estimated: bool}
     */
    private function range(): array
    {
        $run = FetchRun::whereNotNull('range_from')->latest('id')->first();

        if ($run !== null) {
            return ['from' => $run->range_from, 'to' => $run->range_to, 'estimated' => false];
        }

        $estimate = FetchRange::current();

        return [
            'from' => $estimate->from->toDateString(),
            'to' => $estimate->to->toDateString(),
            'estimated' => true,
        ];
    }

    /** @return array<string, mixed> */
    private function runToArray(FetchRun $run): array
    {
        $interrupted = $run->status === FetchRun::STATUS_FAILED
            && $run->error_message === FetchCoordinator::INTERRUPTED_MESSAGE;

        return [
            'id' => $run->id,
            'status' => $run->status,
            'status_label' => $interrupted ? '中断されました' : (self::STATUS_LABELS[$run->status] ?? $run->status),
            'is_running' => $run->isRunning(),
            'cancel_requested' => $run->cancel_requested,
            'target_days' => $run->target_days,
            'processed_days' => $run->processed_days,
            'failed_days' => $run->failed_days,
            'processing_date' => $run->processing_date,
            'retry_message' => $run->retry_message,
            'fetched_count' => $run->fetched_count,
            'inserted_count' => $run->inserted_count,
            'updated_count' => $run->updated_count,
            'error_message' => $run->error_message,
            'started_at' => $this->formatTime($run->started_at),
            'finished_at' => $this->formatTime($run->finished_at),
        ];
    }

    private function formatTime(?CarbonInterface $time): ?string
    {
        return $time?->timezone(config('app.timezone'))->format('Y-m-d H:i');
    }
}

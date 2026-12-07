<?php

namespace App\Services\MarketData;

use App\Jobs\StartFetchRunJob;
use App\Models\FetchDate;
use App\Models\FetchRun;
use App\Services\Backtest\BacktestCoordinator;
use Illuminate\Support\Facades\Log;

/**
 * データ取得の開始・中止・自動復旧の窓口。
 * ダッシュボード（フェーズ3）と artisan コマンドの両方からここを呼ぶ。
 */
final class FetchCoordinator
{
    /** 自動復旧で失敗扱いにしたときのエラー概要。画面はこの文言で「中断されました」と表示する */
    public const INTERRUPTED_MESSAGE = '中断されました';

    public function __construct(private readonly MarketDataJobGuard $guard) {}

    /** API キーが使える状態か（フェイク利用時は不要） */
    public function isApiKeyConfigured(): bool
    {
        return (bool) config('services.jquants.fake') || filled(config('services.jquants.api_key'));
    }

    /**
     * 取得を開始する
     *
     * @throws FetchStartException 開始できない場合（メッセージは画面に出してよい）
     */
    public function start(): FetchRun
    {
        if (! $this->isApiKeyConfigured()) {
            throw new FetchStartException('API キーが未設定です');
        }

        $this->recoverStaleRuns();
        // 止まったままのバックテストが取得を妨げないよう、こちらも復旧しておく
        app(BacktestCoordinator::class)->recoverStaleRuns();

        $run = $this->guard->exclusively(function () {
            if ($reason = $this->guard->busyReason()) {
                throw new FetchStartException($reason);
            }

            return FetchRun::create([
                'status' => FetchRun::STATUS_RUNNING,
                'started_at' => now(),
                'heartbeat_at' => now(),
            ]);
        });

        StartFetchRunJob::dispatch($run->id);

        return $run;
    }

    /**
     * 中止を要求する。ジョブが日付の区切りか待機中に気づいて止まる
     *
     * @return bool 中止要求を出せたか（実行中が無ければ false）
     */
    public function cancel(): bool
    {
        return FetchRun::where('status', FetchRun::STATUS_RUNNING)->update(['cancel_requested' => true]) > 0;
    }

    /**
     * ハートビートが一定時間更新されていない実行中レコードを「中断」扱いにする（docs/01 §7.1）。
     * PC のスリープや Docker 停止でジョブが止まった場合を想定。
     *
     * @return int 中断扱いにした件数
     */
    public function recoverStaleRuns(): int
    {
        $threshold = now()->subMinutes((int) config('services.jquants.stale_minutes'));

        $staleRuns = FetchRun::where('status', FetchRun::STATUS_RUNNING)
            ->where(fn ($q) => $q->where('heartbeat_at', '<', $threshold)->orWhereNull('heartbeat_at'))
            ->get();

        foreach ($staleRuns as $run) {
            self::markRunInterrupted($run, self::INTERRUPTED_MESSAGE);
            Log::warning('データ取得を中断扱いにしました', ['fetch_run_id' => $run->id]);
        }

        return $staleRuns->count();
    }

    /** 実行を失敗にし、処理中だった日付も失敗に戻す */
    public static function markRunInterrupted(FetchRun $run, string $message): void
    {
        FetchDate::where('fetch_run_id', $run->id)
            ->where('status', FetchDate::STATUS_PROCESSING)
            ->update(['status' => FetchDate::STATUS_FAILED, 'error_message' => $message, 'finished_at' => now()]);

        $run->finish(FetchRun::STATUS_FAILED, $message);
    }
}

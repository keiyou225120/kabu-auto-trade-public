<?php

namespace App\Http\Controllers;

use App\Services\Backtest\BacktestCoordinator;
use App\Services\MarketData\FetchCoordinator;
use App\Services\MarketData\FetchStartException;
use App\Services\MarketData\FetchStatusSummary;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Throwable;

/**
 * ダッシュボード（株価データ管理）の画面と、データ取得の操作（docs/01 §8、04 §3）。
 * 開始・中止・自動復旧の判断は FetchCoordinator に任せ、ここでは受け付けと応答の形だけを決める。
 */
class DashboardController extends Controller
{
    public function __construct(
        private readonly FetchCoordinator $coordinator,
        private readonly FetchStatusSummary $summary,
        private readonly BacktestCoordinator $backtests,
    ) {}

    /** 画面を表示する。JS が最初の状態として使えるよう、同じ内容をページにも埋め込む */
    public function index(): View
    {
        $this->recoverStaleRuns();

        return view('dashboard', ['status' => $this->summary->current(), 'stockSetCount' => \App\Models\StockSet::count(), 'metrics' => MetricsController::summary(), 'reference' => $this->referenceSummary()]);
    }

    /** 参考データ（TOPIX・財務サマリー）の件数・最初の日・最後の日（財務は開示日） */
    private function referenceSummary(): array
    {
        $topix = DB::table('topix_daily')->selectRaw('COUNT(*) AS c, MIN(date) AS f, MAX(date) AS l')->first();
        $fins = DB::table('fins_summaries')->selectRaw('COUNT(*) AS c, MIN(disc_date) AS f, MAX(disc_date) AS l')->first();

        return [
            ['label' => 'TOPIX の日足', 'count' => $topix->c, 'first' => $topix->f, 'last' => $topix->l],
            ['label' => '財務サマリー（開示日）', 'count' => $fins->c, 'first' => $fins->f, 'last' => $fins->l],
        ];
    }

    /** 現在の状況（ポーリング用） */
    public function status(): JsonResponse
    {
        $this->recoverStaleRuns();

        return $this->respond();
    }

    /** 取得を開始する。開始できない理由は 409 で返し、画面に表示する */
    public function start(): JsonResponse
    {
        try {
            $this->coordinator->start();
        } catch (FetchStartException $e) {
            return $this->respond($e->getMessage(), 409);
        } catch (Throwable $e) {
            // 詳細はログにだけ出し、画面には概要のみ返す
            Log::error('データ取得を開始できませんでした', ['exception' => $e]);

            return $this->respond('データ取得を開始できませんでした。時間をおいて再度お試しください', 500);
        }

        return $this->respond();
    }

    /** 中止を要求する。ジョブは日付の区切りか待機中に気づいて止まる */
    public function cancel(): JsonResponse
    {
        if (! $this->coordinator->cancel()) {
            return $this->respond('実行中のデータ取得はありません', 409);
        }

        return $this->respond();
    }

    /** 止まったままの取得・バックテストを「中断されました」にする（止まった記録がボタンを塞がないように） */
    private function recoverStaleRuns(): void
    {
        $this->coordinator->recoverStaleRuns();
        $this->backtests->recoverStaleRuns();
    }

    /**
     * JSON 応答の形を 1 つにそろえる：{ status: 最新の状況, message: エラー時の理由 }。
     * エラー時も最新の状況を返すので、JS は画面をずれのない状態に戻せる
     */
    private function respond(?string $message = null, int $httpStatus = 200): JsonResponse
    {
        return response()->json([
            'status' => $this->summary->current(),
            'message' => $message,
        ], $httpStatus);
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\MetricsRun;
use App\Services\MarketData\FetchStartException;
use App\Services\MarketData\MetricsCoordinator;
use Illuminate\Http\JsonResponse;

/**
 * データ管理画面の「事前計算」の欄（docs/03 §14、04 §19）。計算はキューのジョブで行い、画面は進み具合をポーリングする
 */
class MetricsController extends Controller
{
    public function __construct(private readonly MetricsCoordinator $coordinator) {}

    public function status(): JsonResponse
    {
        $this->coordinator->recoverStaleRuns();

        return response()->json(self::summary());
    }

    public function build(): JsonResponse
    {
        try {
            $this->coordinator->start();
        } catch (FetchStartException $e) {
            return response()->json(['message' => $e->getMessage()] + self::summary(), 409);
        }

        return response()->json(self::summary());
    }

    /** 画面に出す状況：直近の実行と、最後に完了した実行 */
    public static function summary(): array
    {
        $latest = MetricsRun::latest('id')->first();
        $completed = MetricsRun::where('status', MetricsRun::STATUS_COMPLETED)->latest('id')->first();

        return [
            'running' => $latest?->isRunning() ?? false,
            'processed' => $latest?->processed_stocks ?? 0,
            'total' => $latest?->total_stocks ?? 0,
            'failed_message' => $latest?->status === MetricsRun::STATUS_FAILED ? $latest->error_message : null,
            'last_completed_at' => $completed?->finished_at?->format('Y-m-d H:i'),
            'row_count' => $completed?->row_count,
        ];
    }
}

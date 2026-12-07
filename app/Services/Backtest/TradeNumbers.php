<?php

namespace App\Services\Backtest;

use Illuminate\Support\Facades\DB;

/**
 * 取引の No（docs/04 §9、2026-11-11）：1 つの結果の中で、買いを約定日の順（同じ日なら記録した順）に 1、2、3…と数える。
 * 売り・上場廃止決済には、対応する買いと同じ No を付ける（1 回の買いから売りまでが 1 つの No）。見送りの記録には付けない。
 * 保存はせず、使うときに数える（過去の結果にもそのまま付く）
 */
final class TradeNumbers
{
    /** @var array<int, int> 買いの取引 ID => No */
    private array $byBuyId;

    public function __construct(int $runId)
    {
        $ids = DB::table('backtest_trades')->where('backtest_run_id', $runId)->where('side', 'buy')
            ->orderBy('execution_date')->orderBy('id')->pluck('id')->all();
        $this->byBuyId = $ids === [] ? [] : array_combine($ids, range(1, count($ids)));
    }

    /** 取引 1 件の No（買いは自分、売り・上場廃止決済は対応する買いの No）。見送りなどは null */
    public function of(object $trade): ?int
    {
        return match ($trade->side) {
            'buy' => $this->byBuyId[$trade->id] ?? null,
            'sell', 'delist' => $trade->buy_trade_id === null ? null : ($this->byBuyId[$trade->buy_trade_id] ?? null),
            default => null,
        };
    }

    /** No の買いの取引 ID（なければ null） */
    public function buyIdOf(int $no): ?int
    {
        $id = array_search($no, $this->byBuyId, true);

        return $id === false ? null : $id;
    }
}

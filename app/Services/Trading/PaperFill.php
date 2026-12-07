<?php

namespace App\Services\Trading;

use App\Models\PlannedOrder;
use App\Models\Portfolio;
use App\Models\PortfolioPosition;
use Illuminate\Support\Facades\DB;

/**
 * 証券会社の代わりに、出す予定の注文を DB の始値（調整後）で約定させる（docs/06 §1 フェーズ 1）。
 * 過去の日付で毎日の判定を回して、つないだ運用・バックテストと一致するかを確かめるために使う。
 * 順番は、つないだ運用と同じく 売り → 上場廃止の決済 → 買い。始値がなければ「約定せず」
 */
final class PaperFill
{
    /** @return array{sold: int, bought: int, not_filled: int, delisted: int} */
    public function fill(Portfolio $portfolio, string $date): array
    {
        return DB::transaction(function () use ($portfolio, $date) {
            $orders = $portfolio->plannedOrders()->where('status', PlannedOrder::STATUS_PLANNED)->where('decision_date', '<', $date)->get();
            $opens = DB::table('daily_quotes')->where('date', $date)->whereIn('code', $orders->pluck('code')->unique()->all())
                ->whereNotNull('adj_open')->pluck('adj_open', 'code')->map(fn ($v) => (float) $v);
            $count = ['sold' => 0, 'bought' => 0, 'not_filled' => 0, 'delisted' => 0];

            // 売り
            foreach ($orders->where('side', 'sell') as $o) {
                $open = $opens[$o->code] ?? null;
                $position = PortfolioPosition::find($o->position_id);
                if (! $open || $position === null || $position->status !== PortfolioPosition::STATUS_OPEN) {
                    $o->forceFill(['status' => PlannedOrder::STATUS_NOT_FILLED])->save();
                    $count['not_filled']++;

                    continue;
                }
                $this->close($position, $open, $date, $o->reason);
                $o->forceFill(['status' => PlannedOrder::STATUS_FILLED, 'filled_on' => $date, 'filled_shares' => $o->shares, 'filled_price' => $open])->save();
                $count['sold']++;
            }

            // 上場廃止：この日にデータがなく、この日より後にもデータがない銘柄は、最後の終値で決済する
            $traded = DB::table('daily_quotes')->where('date', $date)->exists();
            foreach ($traded ? $portfolio->openPositions()->get() : [] as $p) {
                $has = DB::table('daily_quotes')->where('code', $p->code)->where('date', '>=', $date)->whereNotNull('adj_close')->exists();
                if (! $has) {
                    $this->close($p, $p->last_price, $date, 'delist');
                    $portfolio->plannedOrders()->where('status', PlannedOrder::STATUS_PLANNED)->where('position_id', $p->id)
                        ->update(['status' => PlannedOrder::STATUS_NOT_FILLED]);
                    $count['delisted']++;
                }
            }

            // 買い
            foreach ($orders->where('side', 'buy')->sortBy('rank') as $o) {
                $open = $opens[$o->code] ?? null;
                if (! $open || $portfolio->openPositions()->where('code', $o->code)->exists()) {
                    $o->forceFill(['status' => PlannedOrder::STATUS_NOT_FILLED])->save();
                    $count['not_filled']++;

                    continue;
                }
                PortfolioPosition::create([
                    'portfolio_id' => $portfolio->id, 'code' => $o->code, 'shares' => $o->shares, 'buy_price' => $open, 'buy_date' => $date,
                    'peak' => $open, 'last_price' => $open, 'rule_name' => $portfolio->condition_snapshot['name'] ?? null,
                ]);
                $o->forceFill(['status' => PlannedOrder::STATUS_FILLED, 'filled_on' => $date, 'filled_shares' => $o->shares, 'filled_price' => $open])->save();
                $count['bought']++;
            }
            if ($count['sold'] + $count['bought'] > 0) {
                $portfolio->forceFill(['last_fill_on' => $date])->save();
            }

            return $count;
        });
    }

    private function close(PortfolioPosition $p, float $price, string $date, string $reason): void
    {
        $p->forceFill([
            'status' => PortfolioPosition::STATUS_CLOSED, 'sell_price' => $price, 'sell_date' => $date, 'sell_reason' => $reason,
            'pnl' => ($price - $p->buy_price) * $p->shares,
        ])->save();
    }
}

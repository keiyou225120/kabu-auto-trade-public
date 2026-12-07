<?php

namespace App\Services\Trading;

use App\Domain\Trading\Reconciliation;
use App\Models\BrokerSnapshot;
use App\Models\PlannedOrder;
use App\Models\Portfolio;
use App\Models\PortfolioPosition;
use App\Services\Broker\BrokerClient;
use App\Services\Broker\KabuStationClient;
use Illuminate\Support\Facades\DB;

/**
 * 寄付のあと（9:30 ごろ）の取り込み（docs/06 §5・§6）：
 * 1. 送信済みの注文の結果を証券会社から取り込み、帳簿に約定値で記録する（一部約定は約定した分だけ、約定なしは「約定せず」）
 * 2. 証券会社の持ち株・現金を取り込み、帳簿（本番の運用の合計）と突き合わせる。株式分割は株数と最高値を直し、
 *    帳簿にあるのに証券会社にない銘柄は「手動」で売ったものとして記録する（値段は分からないので最後の終値）
 */
final class OrderImporter
{
    public function __construct(private readonly BrokerClient $broker) {}

    /** @return array{filled: int, partial: int, not_filled: int, waiting: int} */
    public function importOrders(Portfolio $portfolio, string $date): array
    {
        $count = ['filled' => 0, 'partial' => 0, 'not_filled' => 0, 'waiting' => 0];
        foreach ($portfolio->plannedOrders()->where('status', PlannedOrder::STATUS_SENT)->orderBy('id')->get() as $o) {
            $b = $this->broker->order($o->broker_order_id);
            if ($b === null || ! $b->finished) {
                $count['waiting']++;

                continue;
            }
            DB::transaction(function () use ($portfolio, $o, $b, $date, &$count) {
                if ($b->filledQty === 0) {
                    $o->forceFill(['status' => PlannedOrder::STATUS_NOT_FILLED, 'filled_shares' => 0])->save();
                    $count['not_filled']++;

                    return;
                }
                $price = $b->averagePrice();
                $status = $b->filledQty < $o->shares ? PlannedOrder::STATUS_PARTIAL : PlannedOrder::STATUS_FILLED;
                $o->forceFill(['status' => $status, 'filled_on' => $date, 'filled_shares' => $b->filledQty, 'filled_price' => $price])->save();
                $count[$status === PlannedOrder::STATUS_PARTIAL ? 'partial' : 'filled']++;

                if ($o->side === 'buy') {
                    PortfolioPosition::create([
                        'portfolio_id' => $portfolio->id, 'code' => $o->code, 'shares' => $b->filledQty, 'buy_price' => $price, 'buy_date' => $date,
                        'peak' => $price, 'last_price' => $price, 'rule_name' => $portfolio->condition_snapshot['name'] ?? null,
                    ]);
                } else {
                    $this->sell(PortfolioPosition::findOrFail($o->position_id), $b->filledQty, $price, $date, $o->reason);
                }
                $portfolio->forceFill(['last_fill_on' => $date])->save();
            });
        }

        return $count;
    }

    /**
     * 証券会社の持ち株・現金を取り込み、本番の運用の帳簿と突き合わせる
     *
     * @param  list<string>  $kinds  突き合わせに入れる運用の種類（ふだんは本番だけ。試運転は trial、try-broker は check）
     * @param  string|null  $scope  記録に付ける口座の名前（live・trial・check）。なければ種類から決める
     * @param  list<int>|null  $portfolioIds  突き合わせに入れる運用（try-broker はその回の運用だけ）。なければ、その種類の回し終えていない運用
     */
    public function reconcile(string $date, array $kinds = [Portfolio::KIND_LIVE], ?string $scope = null, ?array $portfolioIds = null): BrokerSnapshot
    {
        $broker = $this->broker->positions();
        $cash = $this->broker->cash();
        $holdingsValue = $this->broker->holdingsValue();
        $open = PortfolioPosition::query()->where('status', PortfolioPosition::STATUS_OPEN)
            ->whereIn('portfolio_id', $portfolioIds ?? Portfolio::whereIn('kind', $kinds)
                ->where(fn ($q) => $q->whereNull('stop_reason')->orWhere('stop_reason', '!=', Portfolio::STOP_FINISHED))->pluck('id'))->get();
        $ledger = [];
        foreach ($open as $p) {
            $s = KabuStationClient::symbol($p->code);
            $ledger[$s] = ($ledger[$s] ?? 0) + $p->shares;
        }

        $diffs = Reconciliation::compare($ledger, $broker);
        $fixes = [];
        DB::transaction(function () use ($diffs, $open, $date, &$fixes) {
            foreach ($diffs as $d) {
                $held = $open->filter(fn ($p) => KabuStationClient::symbol($p->code) === $d['symbol']);
                if ($d['kind'] === Reconciliation::SPLIT && $held->count() === 1) {
                    $p = $held->first();
                    $r = $d['ratio'];
                    $p->forceFill(['shares' => $p->shares * $r, 'buy_price' => $p->buy_price / $r, 'peak' => $p->peak / $r, 'last_price' => $p->last_price / $r])->save();
                    $fixes[] = "{$d['symbol']}：株式分割（1 → {$r}）として、株数と最高値を直した";
                } elseif ($d['kind'] === Reconciliation::MANUAL_SOLD) {
                    foreach ($held as $p) {
                        $this->sell($p, $p->shares, $p->last_price, $date, 'manual');
                    }
                    $fixes[] = "{$d['symbol']}：証券会社にないので、手で売ったものとして記録した（値段は最後の終値）";
                }
            }
        });

        return BrokerSnapshot::create([
            'date' => $date, 'scope' => $scope ?? (in_array(Portfolio::KIND_LIVE, $kinds, true) ? Portfolio::KIND_LIVE : $kinds[0]), 'taken_at' => now(), 'positions' => $broker, 'cash' => $cash, 'holdings_value' => $holdingsValue,
            'reconciliation' => ['diffs' => $diffs, 'fixes' => $fixes], 'matched' => $diffs === [],
        ]);
    }

    /** 持ち株を売った記録にする。一部だけなら、売った分を別の行（売った）に分け、残りを持ち続ける */
    private function sell(PortfolioPosition $p, int $shares, float $price, string $date, string $reason): void
    {
        $sold = ['status' => PortfolioPosition::STATUS_CLOSED, 'sell_price' => $price, 'sell_date' => $date, 'sell_reason' => $reason, 'pnl' => ($price - $p->buy_price) * $shares];
        if ($shares >= $p->shares) {
            $p->forceFill($sold)->save();

            return;
        }
        $p->replicate()->fill(['shares' => $shares] + $sold)->save();
        $p->forceFill(['shares' => $p->shares - $shares])->save();
    }
}

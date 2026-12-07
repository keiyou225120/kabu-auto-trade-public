<?php

namespace App\Services\Trading;

use App\Domain\Backtest\DayDecider;
use App\Domain\MarketData\Decimal;
use App\Models\FetchDate;
use App\Models\PlannedOrder;
use App\Models\Portfolio;
use App\Models\PortfolioDaily;
use App\Models\PortfolioDecision;
use App\Models\PortfolioPosition;
use App\Services\Backtest\BacktestTarget;
use App\Services\Backtest\DatabasePriceSource;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 売買ルールを使う運用の夕方の判定（docs/06 §9、2026-11-24）。運用 1 本について、その日の終値で
 * 1. 持ち株の最後の値・最高値を直し、評価額と最大 DD を出す（最大 DD −25% で停止中にする）
 * 2. 判断の日なら、バックテストと同じ部品（DayDecider）で売り・買いを決め、「出す予定の注文」にする。停止中は売りだけ
 * 3. 判断の日でなくても、前に出して売れなかった売りを、もう一度出す（本番・試運転だけ。replay はバックテストと同じく持ち続ける）
 * 4. 判断の中身（並びの上位・物差しの値・外した銘柄）と日ごとの評価を保存する
 *
 * 株価は、バックテストと同じ日足（調整後）を同じ形（DatabasePriceSource）で読む。事前計算の表は使わない
 */
final class ConditionDecision
{
    /** 判断の中身として保存する並びの件数（上から） */
    public const KEEP_RANKS = 30;

    /** 売れなかった売りを出し直す状態（寄らず・弾かれた・一部だけ約定・締め切りまでに送れなかった） */
    private const RETRY_STATUSES = [PlannedOrder::STATUS_NOT_FILLED, PlannedOrder::STATUS_ERROR, PlannedOrder::STATUS_PARTIAL, PlannedOrder::STATUS_SKIPPED];

    /**
     * @return array{skipped: bool, decision_day?: bool, sells?: int, buys?: int, retries?: int, value?: float, drawdown?: float, stopped?: bool}
     */
    public function run(Portfolio $portfolio, string $date): array
    {
        if ($portfolio->last_decision_on !== null && $portfolio->last_decision_on >= $date) {
            return ['skipped' => true]; // 同じ日の判定は 2 回しない
        }
        $condition = $portfolio->condition();
        $isDecisionDay = DayDecider::isDecisionDay($condition->decisionFrequency, $date, TradingCalendar::nextBusinessDay($date));
        // 判断の日の計算（日足の読み込みが重い）は、帳簿を書く前に済ませる
        $open = $portfolio->openPositions()->get()->keyBy('code');
        $decided = $isDecisionDay ? $this->decide($portfolio, $date, $open) : null;

        return DB::transaction(function () use ($portfolio, $date, $open, $decided, $isDecisionDay) {
            // 1. 最後の値・最高値（その日の終値がない銘柄は前の値のまま）と評価額・最大 DD
            $closes = DB::table('daily_quotes')->where('date', $date)->whereIn('code', $open->keys()->all())->whereNotNull('adj_close')
                ->pluck('adj_close', 'code')->map(fn ($v) => (float) $v);
            $unrealized = 0.0;
            foreach ($open as $code => $p) {
                if (isset($closes[$code])) {
                    $p->forceFill(['last_price' => $closes[$code], 'peak' => max($p->peak, $closes[$code])])->save();
                }
                $unrealized += ($p->last_price - $p->buy_price) * $p->shares;
            }
            $realized = (float) $portfolio->positions()->where('status', PortfolioPosition::STATUS_CLOSED)->sum('pnl');
            $value = $portfolio->capital + $realized + $unrealized;
            $peak = max($portfolio->dd_peak ?? (float) $portfolio->capital, $value);
            $drawdown = ($value / $peak - 1) * 100;
            $portfolio->dd_peak = $peak;
            if (! $portfolio->isStopped() && $drawdown <= Portfolio::MAX_DRAWDOWN_PCT) {
                $portfolio->forceFill(['status' => Portfolio::STATUS_STOPPED, 'stop_reason' => Portfolio::STOP_DRAWDOWN, 'stopped_on' => $date]);
            }

            // 2. 判断の日の売り・買い
            $count = ['sells' => 0, 'buys' => 0, 'retries' => 0];
            if ($decided !== null) {
                foreach ($decided['orders'] as $o) {
                    if ($o['side'] === 'sell') {
                        $groups = $o['reason']['groups'];
                        PlannedOrder::create([
                            'portfolio_id' => $portfolio->id, 'decision_date' => $date, 'side' => 'sell', 'code' => $o['code'],
                            'shares' => $open[$o['code']]->shares, 'reason' => 'rule_'.$groups[0]['group'], 'reason_detail' => $groups, 'position_id' => $open[$o['code']]->id,
                        ]);
                        $count['sells']++;
                    } elseif (! $portfolio->isStopped()) {
                        PlannedOrder::create([
                            'portfolio_id' => $portfolio->id, 'decision_date' => $date, 'side' => 'buy', 'code' => $o['code'],
                            'shares' => $o['quantity'], 'reason' => 'rank', 'rank' => $o['reason']['rank'], 'reason_detail' => $o['reason'],
                        ]);
                        $count['buys']++;
                    }
                }
                PortfolioDecision::updateOrCreate(['portfolio_id' => $portfolio->id, 'date' => $date], [
                    'universe_count' => $decided['universe_count'], 'cut_count' => $decided['cut_count'], 'candidates' => $decided['candidates'],
                    'kept_codes' => $decided['kept_codes'],
                ]);
            } elseif ($portfolio->kind !== Portfolio::KIND_REPLAY) {
                // 3. 前に出して売れなかった売り（寄らず・弾かれた・一部だけ約定）を、次の営業日にもう一度出す
                $count['retries'] = $this->retrySells($portfolio, $date);
            }

            // 4. 日ごとの評価
            PortfolioDaily::updateOrCreate(['portfolio_id' => $portfolio->id, 'date' => $date], [
                'value' => round($value, 2), 'realized' => round($realized, 2), 'unrealized' => round($unrealized, 2), 'peak' => round($peak, 2),
                'drawdown' => round($drawdown, 4), 'positions' => $open->count(), 'rule_name' => $portfolio->condition_snapshot['name'] ?? null,
                'switched' => $isDecisionDay, 'buy_stopped' => $portfolio->isStopped(),
            ]);
            $portfolio->last_decision_on = $date;
            $portfolio->save();

            return ['skipped' => false, 'decision_day' => $isDecisionDay] + $count + ['value' => $value, 'drawdown' => $drawdown, 'stopped' => $portfolio->isStopped()];
        });
    }

    /**
     * 判断の日の計算：さかのぼる日数分の日足で履歴を作り、帳簿の持ち株を渡して DayDecider で決める
     *
     * @param  Collection<string, PortfolioPosition>  $open
     * @return array{orders: list<array<string, mixed>>, candidates: list<array<string, mixed>>, kept_codes: list<string>, universe_count: int, cut_count: int}
     */
    private function decide(Portfolio $portfolio, string $date, $open): array
    {
        $condition = $portfolio->condition();
        $window = $this->window($date, $condition->lookbackDays());
        $target = $portfolio->targetSpec();
        $universe = BacktestTarget::codes($target);
        $inUniverse = array_flip($universe);
        $source = new DatabasePriceSource($universe, BacktestTarget::eligibleMarkets($target), BacktestTarget::otherCodes($target));

        $histories = [];
        $quotes = [];
        foreach ($window as $dayNumber => $t) {
            $quotes = $source->quotesOn($t);
            foreach ($quotes as $code => $quote) {
                if (isset($inUniverse[$code]) && $quote['close'] !== null) {
                    ($histories[$code] ??= $condition->newHistory())->push($quote['close'], $quote['volume'] ?? null, $quote['turnover'] ?? null, $dayNumber);
                }
            }
        }
        $dayNumber = count($window) - 1;
        $index = array_flip($window);
        $lots = [];
        foreach ($open as $code => $p) {
            // 買った日の番号（売り E の保有日数）。さかのぼる期間より前に買った銘柄は、営業日を数えてさかのぼる
            $day = $index[$p->buy_date] ?? -FetchDate::where('status', FetchDate::STATUS_DONE)->whereBetween('date', [$p->buy_date, $window[0]])->count() + 1;
            $lots[$p->id] = ['code' => $code, 'quantity' => $p->shares, 'peak' => Decimal::normalize((string) $p->peak, 6), 'day' => $day,
                'price' => Decimal::normalize($p->buy_price, 6)];
        }
        // 確定損益（余ったお金で株数を足すときに使う）
        $realized = Decimal::normalize($portfolio->positions()->where('status', PortfolioPosition::STATUS_CLOSED)->sum('pnl'), 6) ?? '0';

        $result = (new DayDecider($condition))->decide($date, $dayNumber, $histories, $quotes, $lots, true, $realized);
        $ranked = array_values(array_filter($result['candidates'], fn ($c) => $c['rank'] !== null));
        $cut = array_values(array_filter($result['candidates'], fn ($c) => $c['rank'] === null));

        return [
            'orders' => $result['orders'],
            'candidates' => [...array_slice($ranked, 0, self::KEEP_RANKS), ...$cut],
            'kept_codes' => array_column($ranked, 'code'),
            'universe_count' => count($ranked) + count($cut),
            'cut_count' => count($cut),
        ];
    }

    /**
     * 判断の日までの営業日（さかのぼる日数 ＋ 判断の日）。バックテストと同じく、日足を取得済みの営業日で数える
     *
     * @return list<string>
     */
    private function window(string $date, int $lookback): array
    {
        $days = FetchDate::where('status', FetchDate::STATUS_DONE)->where('date', '<=', $date)
            ->orderByDesc('date')->limit($lookback + 1)->pluck('date')->map(fn ($d) => substr((string) $d, 0, 10))->all();

        return array_reverse($days);
    }

    /**
     * 前の晩の送信で弾かれた売りを、朝の送信でもう一度送れるよう予定に戻す（1 回だけ。2026-11-24 検証担当の確認）。
     * 一時的な理由で弾かれたなら、翌朝送ればその日の寄付で売れる。朝も弾かれたら、その日の夕方に出し直す（retrySells）
     *
     * @return int 予定に戻した件数
     */
    public static function requeueRejectedSells(Portfolio $portfolio): int
    {
        if ($portfolio->last_decision_on === null) {
            return 0;
        }
        $count = 0;
        foreach ($portfolio->plannedOrders()->where('side', 'sell')->where('decision_date', $portfolio->last_decision_on)
            ->where('status', PlannedOrder::STATUS_ERROR)->get() as $o) {
            if ($o->reason_detail['morning_retry'] ?? false) {
                continue;
            }
            $o->forceFill(['status' => PlannedOrder::STATUS_PLANNED, 'broker_order_id' => null, 'sent_at' => null,
                'reason_detail' => ($o->reason_detail ?? []) + ['morning_retry' => true, 'evening_error' => $o->error_message],
                'error_message' => '前の晩に弾かれたので、朝にもう一度送る'])->save();
            $count++;
        }

        return $count;
    }

    /** 前に出して売れなかった売りを出し直す。戻り値は出し直した件数 */
    private function retrySells(Portfolio $portfolio, string $date): int
    {
        $count = 0;
        $last = $portfolio->plannedOrders()->where('side', 'sell')->where('decision_date', '<', $date)->max('decision_date');
        if ($last === null) {
            return 0;
        }
        foreach ($portfolio->plannedOrders()->where('side', 'sell')->where('decision_date', $last)->whereIn('status', self::RETRY_STATUSES)->get() as $o) {
            $position = PortfolioPosition::find($o->position_id);
            // 一部だけ約定した売りは、残りの持ち株（同じ行に残る）を売る
            if ($position === null || $position->status !== PortfolioPosition::STATUS_OPEN) {
                continue;
            }
            PlannedOrder::create([
                'portfolio_id' => $portfolio->id, 'decision_date' => $date, 'side' => 'sell', 'code' => $o->code, 'shares' => $position->shares,
                'reason' => 'retry', 'reason_detail' => ['retry_of' => $o->id, 'original' => $o->reason_detail], 'position_id' => $position->id,
            ]);
            $count++;
        }

        return $count;
    }
}

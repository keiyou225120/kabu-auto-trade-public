<?php

namespace App\Services\Trading;

use App\Models\FetchDate;
use App\Models\PlannedOrder;
use App\Models\Portfolio;
use App\Services\Broker\BrokerClient;
use App\Services\Broker\BrokerOrderRejected;
use App\Services\Broker\BrokerUnavailable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;

/**
 * 注文予定の送信（docs/06 §5・§6）。夕方の判定のあと（引け後）か、翌朝の締め切り（8:50）までに送る。
 *
 * - 送るのは、その運用の最後の判定の予定だけ。前の判定の予定で送らなかったものは「見送り」にする
 * - 判定の日から営業日をまたいでしまった予定（締め切りを過ぎた予定）は「見送り」にする
 * - 売りが先、買いは順位の高い順。買いの前後で現物買付可能額を記録する（成行がいくら押さえられたかを残す）
 * - 弾かれた注文は「エラー」（余力不足は「買えない」扱い。次点は買わない）。つながらなくなったら、残りは予定のまま次に送る
 */
final class OrderSender
{
    public function __construct(private readonly BrokerClient $broker, private readonly int $pauseMicroseconds = 150_000) {}

    /** @return array{sent: int, rejected: int, skipped: int, waiting: int, message: ?string} */
    public function send(Portfolio $portfolio, CarbonInterface $now): array
    {
        $result = ['sent' => 0, 'rejected' => 0, 'skipped' => 0, 'waiting' => 0, 'message' => null];
        $latest = $portfolio->last_decision_on;
        if ($latest === null) {
            return $result;
        }
        $result['skipped'] += $portfolio->plannedOrders()->where('status', PlannedOrder::STATUS_PLANNED)->where('decision_date', '<', $latest)
            ->update(['status' => PlannedOrder::STATUS_SKIPPED, 'error_message' => '新しい判定が出たので送らなかった']);

        $orders = $portfolio->plannedOrders()->where('status', PlannedOrder::STATUS_PLANNED)->where('decision_date', $latest)->get()
            ->sortBy(fn (PlannedOrder $o) => [$o->side === 'sell' ? 0 : 1, $o->rank ?? 0, $o->code])->values();
        if ($orders->isEmpty()) {
            return $result;
        }

        $window = self::window($latest, $now);
        if ($window === 'late') {
            $result['skipped'] += $portfolio->plannedOrders()->whereIn('id', $orders->pluck('id'))
                ->update(['status' => PlannedOrder::STATUS_SKIPPED, 'error_message' => '締め切り（'.config('services.kabu.send_deadline').'）までに送れなかった']);

            return $result;
        }
        if ($window === 'early') {
            $result['waiting'] = $orders->count();
            $result['message'] = '引け前なので、まだ送りません';

            return $result;
        }
        if (! $this->broker->isAvailable()) {
            $result['waiting'] = $orders->count();
            $result['message'] = 'kabuステーションにログインしていないので、まだ送りません';

            return $result;
        }

        foreach ($orders as $i => $o) {
            try {
                $before = $o->side === 'buy' ? $this->broker->cash() : null;
                $id = $this->broker->sendOrder($o->code, $o->side, $o->shares);
                $after = $o->side === 'buy' ? $this->broker->cash() : null;
                $o->forceFill(['status' => PlannedOrder::STATUS_SENT, 'broker_order_id' => $id, 'sent_at' => $now, 'cash_before' => $before, 'cash_after' => $after])->save();
                $result['sent']++;
            } catch (BrokerOrderRejected $e) {
                $o->forceFill(['status' => PlannedOrder::STATUS_ERROR, 'error_message' => mb_substr($e->getMessage(), 0, 250), 'sent_at' => $now])->save();
                $result['rejected']++;
            } catch (BrokerUnavailable $e) {
                // パスワード・トークンは例外のメッセージに入れていないので、そのままログに出してよい
                Log::warning('注文の送信の途中で証券会社とつながらなくなりました', ['portfolio_id' => $portfolio->id, 'message' => $e->getMessage()]);
                $result['waiting'] = $orders->count() - $i;
                $result['message'] = $e->getMessage();
                break;
            }
            if ($this->pauseMicroseconds > 0) {
                usleep($this->pauseMicroseconds); // 発注は秒間 10 件まで（公式の流量制限）
            }
        }

        return $result;
    }

    /**
     * 今送ってよいか：'ok'（判定の日の引け後、または次の営業日の締め切り前）、'early'（判定の日の引け前）、'late'（締め切りを過ぎた）
     */
    public static function window(string $decisionDate, CarbonInterface $now): string
    {
        $today = $now->toDateString();
        $time = $now->format('H:i');
        if ($today === $decisionDate) {
            return $time >= config('services.kabu.send_after') ? 'ok' : 'early';
        }
        if ($today < $decisionDate) {
            return 'early';
        }
        // 判定の日と今日の間に営業日が挟まっていたら、その営業日の寄付はもう過ぎている
        $between = new \DatePeriod(new \DateTimeImmutable($decisionDate.' +1 day'), new \DateInterval('P1D'), new \DateTimeImmutable($today));
        $holidays = FetchDate::where('status', FetchDate::STATUS_HOLIDAY)->whereBetween('date', [$decisionDate, $today])->pluck('date')->flip();
        foreach ($between as $d) {
            if ((int) $d->format('N') <= 5 && ! isset($holidays[$d->format('Y-m-d')])) {
                return 'late';
            }
        }

        // 今日が休みの日（土日・祝日）なら、まだ寄付が来ていないので時刻に関係なく送ってよい
        if ((int) $now->format('N') > 5 || FetchDate::where('status', FetchDate::STATUS_HOLIDAY)->where('date', $today)->exists()) {
            return 'ok';
        }

        return $time < config('services.kabu.send_deadline') ? 'ok' : 'late';
    }
}

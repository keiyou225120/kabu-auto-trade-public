<?php

namespace App\Services\Broker;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * 作り物の証券会社（docs/06 §6）。口座開設前の確かめとテストで、本物（KabuStationClient）の代わりに使う。
 * 状態（ログイン・現金・注文・持ち株）はキャッシュに置くので、コマンドや画面をまたいで続く。
 *
 * - settle($date)：その日の寄付を再現する。送信済みの注文を、DB のその日の始値（調整後）で約定させる。始値がなければ約定せず終了（寄らず）
 * - 確かめのために、ログアウト・余力不足（買いを弾く額）・売買停止（銘柄ごとの結果コード）・一部約定を起こせる
 * - 口座は名前で分ける（2026-11-24）：trial（毎日回す試運転）・check（try-broker）・live（テストで本番の代わりにするとき）。
 *   try-broker を回しても、試運転の口座は消えない
 */
final class FakeBrokerClient implements BrokerClient
{
    public const ACCOUNT_LIVE = 'live';

    public const ACCOUNT_TRIAL = 'trial';

    public const ACCOUNT_CHECK = 'check';

    private readonly string $key;

    public function __construct(public readonly string $account = self::ACCOUNT_LIVE)
    {
        // 本番の代わりの口座は、口座を分ける前と同じキー（今の状態を引き継ぐ）
        $this->key = $account === self::ACCOUNT_LIVE ? 'fake-broker-state' : "fake-broker-state:{$account}";
    }

    public function isAvailable(): bool
    {
        return $this->state()['available'];
    }

    public function sendOrder(string $code, string $side, int $shares): string
    {
        $s = $this->state();
        if (! $s['available']) {
            throw new BrokerUnavailable('作り物の証券会社：ログインしていません');
        }
        $symbol = KabuStationClient::symbol($code);
        if (isset($s['rejects'][$symbol])) {
            throw new BrokerOrderRejected($s['rejects'][$symbol], '作り物の証券会社：注文が受け付けられませんでした（コード '.$s['rejects'][$symbol].'）');
        }
        if ($side === 'buy' && $s['cash'] < $s['hold_per_buy']) {
            throw new BrokerOrderRejected(BrokerOrderRejected::INSUFFICIENT_FUNDS, '余力不足（可能額不正エラー）（コード 21）');
        }
        if ($side === 'sell' && ($s['positions'][$symbol] ?? 0) < $shares) {
            throw new BrokerOrderRejected(16, '取引数量不正エラー（コード 16：持ち株が足りません）');
        }
        // 作り直し（reset）のあとも前の試しの注文番号と重ならないよう、作った時刻を入れる（注文番号は DB で一意）。口座が違っても重ならないよう口座名も入れる
        $id = sprintf('FAKE%s%s%06d', $this->account === self::ACCOUNT_LIVE ? '' : strtoupper($this->account).'-', now()->format('ymdHis'), ++$s['seq']);
        $s['orders'][$id] = ['code' => $code, 'symbol' => $symbol, 'side' => $side, 'qty' => $shares, 'cum' => 0, 'finished' => false, 'executions' => []];
        if ($side === 'buy') {
            $s['cash'] -= $s['hold_per_buy']; // 成行の買いは余力を押さえる（押さえ方は口座開設時に確かめる。ここでは決まった額）
        }
        $this->save($s);

        return $id;
    }

    public function order(string $orderId): ?BrokerOrder
    {
        $o = $this->state()['orders'][$orderId] ?? null;

        return $o === null ? null : new BrokerOrder($orderId, $o['qty'], $o['cum'], $o['finished'], $o['executions']);
    }

    public function positions(): array
    {
        $this->ensureAvailable();

        return array_filter($this->state()['positions']);
    }

    public function cash(): float
    {
        $this->ensureAvailable();

        return $this->state()['cash'];
    }

    /** 持ち株の時価：最後に寄付を再現した日（なければ最新）までの最後の終値（調整後）× 株数 */
    public function holdingsValue(): float
    {
        $this->ensureAvailable();
        $s = $this->state();
        $sum = 0.0;
        foreach (array_filter($s['positions']) as $symbol => $qty) {
            $price = DB::table('daily_quotes')->where('code', $symbol.'0')->when($s['date'] ?? null, fn ($q, $d) => $q->where('date', '<=', $d))
                ->whereNotNull('adj_close')->orderByDesc('date')->value('adj_close');
            $sum += $qty * (float) $price;
        }

        return $sum;
    }

    /**
     * その日の寄付を再現する（送信済みで終わっていない注文を、始値で約定させる）
     *
     * @return int 約定した注文の数
     */
    public function settle(string $date): int
    {
        $s = $this->state();
        $filled = 0;
        foreach ($s['orders'] as $id => &$o) {
            if ($o['finished']) {
                continue;
            }
            $open = DB::table('daily_quotes')->where('code', $o['code'])->where('date', $date)->value('adj_open');
            $o['finished'] = true;
            if ($open === null) {
                if ($o['side'] === 'buy') {
                    $s['cash'] += $s['hold_per_buy'];
                }

                continue; // 寄らず：約定なしで終了
            }
            $qty = isset($s['partial'][$o['symbol']]) ? min($o['qty'], $s['partial'][$o['symbol']]) : $o['qty'];
            $o['cum'] = $qty;
            $o['executions'] = [['price' => (float) $open, 'qty' => $qty]];
            if ($o['side'] === 'buy') {
                $s['positions'][$o['symbol']] = ($s['positions'][$o['symbol']] ?? 0) + $qty;
                $s['cash'] += $s['hold_per_buy'] - $qty * $open;
            } else {
                $s['positions'][$o['symbol']] -= $qty;
                $s['cash'] += $qty * $open;
            }
            $filled++;
        }
        unset($o);
        $s['date'] = $date;
        $this->save($s);

        return $filled;
    }

    /** 状態を変える（確かめ用）：available・cash・hold_per_buy・rejects（4 桁コード => 結果コード）・partial（4 桁コード => 約定する株数）・positions */
    public function configure(array $changes): void
    {
        $this->save(array_replace($this->state(), $changes));
    }

    public function reset(float $cash = 6_000_000, float $holdPerBuy = 300_000): void
    {
        Cache::forget($this->key);
        $this->configure(['cash' => $cash, 'hold_per_buy' => $holdPerBuy]);
    }

    public function state(): array
    {
        return Cache::get($this->key) ?? ['available' => true, 'cash' => 6_000_000.0, 'hold_per_buy' => 300_000.0, 'seq' => 0, 'orders' => [], 'positions' => [], 'rejects' => [], 'partial' => []];
    }

    private function save(array $s): void
    {
        Cache::forever($this->key, $s);
    }

    private function ensureAvailable(): void
    {
        if (! $this->state()['available']) {
            throw new BrokerUnavailable('作り物の証券会社：ログインしていません');
        }
    }
}

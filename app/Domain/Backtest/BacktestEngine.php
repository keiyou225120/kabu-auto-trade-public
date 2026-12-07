<?php

namespace App\Domain\Backtest;

/**
 * バックテストの日次処理（docs/03 §3〜4）。DB を知らない純粋な PHP クラス。
 *
 * 開始日〜終了日の各営業日 t について、次の順で処理する。
 *   0. 上場廃止の決済（保有銘柄のデータがもう来ない場合。§3.5）
 *   1. 約定：前営業日に決めた注文を t の始値／終値で約定する（始値 → 終値、同じ時刻なら売り → 買い）。
 *      売り F（利確・損切り）を使うときは、始値の約定と終値の約定の間に、日中の高値・安値で判定して売る
 *   2. 評価：t の終値で保有銘柄を評価し、累積損益・日次損益を記録する
 *   3. 判断（t が終了日でない場合）：t を判断日として売り判定 → 買い判定し、翌営業日の注文を作る
 *
 * 判断には「判断日までに確定した終値」だけを使い、約定は必ず翌営業日に行う（先読みしない）。
 */
final class BacktestEngine
{
    private BacktestCondition $condition;

    /** @var array<string, PriceHistory> 銘柄コード => 終値の履歴（対象銘柄のみ） */
    private array $histories = [];

    /** @var array<string, string> 銘柄コード => 直近の終値（評価日に終値がない銘柄の評価に使う：暫定 T7） */
    private array $lastClose = [];

    /** @var array<int, array{trade: int, code: string, price: string, quantity: int, date: string, day: int, peak: string}> 保有（買い 1 回ごと）。day は買った日の番号、peak は売り D の最高値 */
    private array $lots = [];

    /** @var list<array<string, mixed>> */
    private array $trades = [];

    private string $realized = '0';

    /** 買い条件と株価条件を満たしたのに、枠がいっぱいで買えなかった件数（銘柄 × 日）と、それが起きた日数 */
    private int $missedBuyCount = 0;

    private int $missedBuyDays = 0;

    /** 処理中の日が、営業日の並びの何番目か（売り E の保有日数を数えるのに使う） */
    private int $dayNumber = 0;

    /** @var (callable(string, list<array<string, mixed>>): void)|null 判断日ごとの通過銘柄と買いの判定を受け取る（CSV 出力用） */
    private $onCandidates = null;

    /** 買わなかった理由（CSV の「買わなかった理由」の値） */
    public const SKIP_NO_SLOT = 'no_slot';

    public const SKIP_HELD = 'held';

    public const SKIP_PRICE_OVER = 'price_over';

    public const SKIP_PRICE_UNDER = 'price_under';

    public const SKIP_ZERO_QUANTITY = 'zero_quantity';

    /** 売り F（利確・損切り）で日中に売ったときの約定タイミング */
    public const TIMING_INTRADAY = 'intraday';

    /**
     * @param  list<string>  $tradingDays  遡り期間の最初の日〜終了日までの営業日（古い順）
     * @param  list<string>  $universe  スクリーニングの母集団（普通株かつ対象市場）の銘柄コード
     * @param  array<string, string>  $lastDataDates  銘柄コード => その銘柄の最終データ日（上場廃止の判定用）
     * @param  string  $latestDataDate  データ全体の最新日
     * @param  (callable(int $processed, int $total): bool)|null  $onProgress  1 日終わるごとに呼ぶ。false を返したら中止する
     * @param  (callable(string $decisionDate, list<array<string, mixed>> $candidates): void)|null  $onCandidates
     *   判断日ごとに、スクリーニングを通過した全銘柄（順位順）と買いの判定を渡す。渡すだけで、計算や結果は変わらない
     *   各要素：code, rank, score, rates（期間 => 上昇率）, close（判断日の終値）, decision（buy / skip）, skip_reason（SKIP_*）
     *
     * @throws BacktestCancelledException
     */
    public function run(
        BacktestCondition $condition,
        PriceSource $source,
        array $tradingDays,
        string $startDate,
        string $endDate,
        array $universe,
        array $lastDataDates,
        string $latestDataDate,
        ?callable $onProgress = null,
        ?callable $onCandidates = null,
    ): BacktestResult {
        $this->condition = $condition;
        $this->onCandidates = $onCandidates;
        $this->histories = $this->lastClose = $this->lots = $this->trades = [];
        $this->realized = '0';
        $this->missedBuyCount = $this->missedBuyDays = 0;

        $decider = new DayDecider($condition);
        $bracketJudge = $condition->usesBracket() ? new BracketJudge($condition->sellTakeProfitPct, $condition->sellStopLossPct) : null;
        $inUniverse = array_flip($universe);

        $days = array_values(array_filter($tradingDays, fn ($d) => $d <= $endDate));
        $testDays = array_values(array_filter($days, fn ($d) => $d >= $startDate));
        $lastDay = end($testDays);
        $total = count($testDays);

        $orders = [];
        $daily = [];
        $previousCumulative = '0';
        $processed = 0;

        foreach ($days as $dayNumber => $t) {
            $this->dayNumber = $dayNumber;
            // 判断日までの終値を履歴に積む（遡り期間の日は積むだけ）
            $quotes = $source->quotesOn($t);
            foreach ($quotes as $code => $quote) {
                if (isset($inUniverse[$code]) && $quote['close'] !== null) {
                    ($this->histories[$code] ??= $condition->newHistory())->push($quote['close'], $quote['volume'] ?? null, $quote['turnover'] ?? null, $dayNumber);
                    $this->lastClose[$code] = $quote['close'];
                }
            }
            if ($t < $startDate) {
                continue;
            }

            // 0. 上場廃止：最終データ日より後のデータが全体の最新日まで無い保有銘柄を、最終データ日の終値で決済する
            foreach ($this->lots as $lotId => $lot) {
                $last = $lastDataDates[$lot['code']] ?? null;
                if ($last !== null && $last < $t && $last < $latestDataDate) {
                    $this->close($lotId, 'delist', null, $last, null, $this->lastClose[$lot['code']], null);
                }
            }

            // 1. 約定：寄付の注文 → 日中の利確・損切り（F）→ 引けの注文（docs/03 §3.1）
            $sorted = $this->sortOrders($orders);
            foreach ($sorted as $order) {
                if ($order['timing'] === BacktestCondition::TIMING_OPEN) {
                    $this->execute($order, $t, $quotes);
                }
            }
            if ($bracketJudge !== null) {
                $this->bracket($bracketJudge, $t, $quotes);
            }
            foreach ($sorted as $order) {
                if ($order['timing'] === BacktestCondition::TIMING_CLOSE) {
                    $this->execute($order, $t, $quotes);
                }
            }

            // 売り D の最高値を、その日の終値で更新する（寄付で買った日は、その日の終値も「買った後」に入る）
            foreach ($this->lots as $lotId => $lot) {
                $close = $quotes[$lot['code']]['close'] ?? null;
                if ($close !== null && Num::compare($close, $lot['peak']) > 0) {
                    $this->lots[$lotId]['peak'] = $close;
                }
            }

            // 2. 評価
            $unrealized = $this->unrealized();
            $cumulative = bcadd($this->realized, $unrealized, Num::SCALE);
            $daily[] = [
                'date' => $t,
                'realized_cum' => $this->realized,
                'unrealized' => $unrealized,
                'cumulative_pnl' => $cumulative,
                'daily_pnl' => bcsub($cumulative, $previousCumulative, Num::SCALE),
                'holding_count' => count($this->lots),
            ];
            $previousCumulative = $cumulative;

            // 3. 判断（終了日は判断しない：暫定 T4）。月末だけ・週末だけの条件なら、その月・週の最後の営業日だけ判断する（2026-11-19、週末は 2026-11-24）
            $isDecisionDay = DayDecider::isDecisionDay($condition->decisionFrequency, $t, $days[$dayNumber + 1] ?? null);
            $orders = $t === $lastDay || ! $isDecisionDay ? [] : $this->decide($t, $quotes, $decider);

            $processed++;
            if ($onProgress !== null && $onProgress($processed, $total) === false) {
                throw new BacktestCancelledException('中止しました');
            }
        }

        return new BacktestResult($this->trades, $daily, $this->holdingsAtEnd(), $this->summary($daily));
    }

    /**
     * 判断日 D の売り判定と買い判定（中身は DayDecider。本番の夕方の判定と同じ部品）。翌営業日に約定する注文を返す
     *
     * @param  array<string, array{open: ?string, close: ?string}>  $quotes
     * @return list<array<string, mixed>>
     */
    private function decide(string $d, array $quotes, DayDecider $decider): array
    {
        $result = $decider->decide($d, $this->dayNumber, $this->histories, $quotes, $this->lots, $this->onCandidates !== null, $this->realized);
        if ($result['missed'] > 0) {
            $this->missedBuyCount += $result['missed'];
            $this->missedBuyDays++;
        }
        if ($this->onCandidates !== null) {
            ($this->onCandidates)($d, $result['candidates']);
        }

        return $result['orders'];
    }

    /**
     * 前営業日に決めた注文を 1 件約定する
     *
     * @param  array<string, mixed>  $order
     * @param  array<string, array<string, ?string>>  $quotes
     */
    private function execute(array $order, string $t, array $quotes): void
    {
        $price = $quotes[$order['code']][$order['timing']] ?? null;
        if ($order['side'] === 'sell') {
            if (! isset($this->lots[$order['lot']])) {
                return; // 上場廃止、または日中の利確・損切り（F）で決済済み
            }
            if ($price === null) {
                // 約定価格がない（売買停止など）：見送って保有を続ける（暫定 T5）
                $this->record('sell_skipped', $order, $t, null, $this->lots[$order['lot']]['quantity'], null, $this->lots[$order['lot']]['trade']);
            } else {
                $this->close($order['lot'], 'sell', $order['decision_date'], $t, $order['timing'], $price, $order['reason']);
            }
        } elseif ($price === null) {
            // 買い：見送り。その枠は空いたまま
            $this->record('buy_skipped', $order, $t, null, $order['quantity'], null, null);
        } else {
            $index = $this->record('buy', $order, $t, $price, $order['quantity'], null, null);
            $this->lots[$index] = [
                'trade' => $index, 'code' => $order['code'], 'price' => $price, 'quantity' => $order['quantity'], 'date' => $t,
                'day' => $this->dayNumber, 'peak' => $price,
            ];
        }
    }

    /**
     * 売り F：いま持っている銘柄を、その日の高値・安値で利確・損切りの判定をする（docs/03 §3.2）。
     * 寄付の約定の後に呼ぶので、寄付で買ったばかりの銘柄も当日から判定する。引けで買う銘柄は翌日から
     *
     * @param  array<string, array<string, ?string>>  $quotes
     */
    private function bracket(BracketJudge $judge, string $t, array $quotes): void
    {
        foreach ($this->lots as $lotId => $lot) {
            $quote = $quotes[$lot['code']] ?? null;
            $hit = $quote === null ? null : $judge->judge($lot['price'], $quote['open'], $quote['high'], $quote['low']);
            if ($hit === null) {
                continue;
            }
            $reason = ['groups' => [[
                'group' => 'F', 'kind' => $hit['kind'], 'line' => Num::round($hit['line'], 4), 'gap' => $hit['gap'],
            ]]];
            // 日中の売りは、判断日＝約定日として記録する
            $this->close($lotId, 'sell', $t, $t, self::TIMING_INTRADAY, $hit['price'], $reason);
        }
    }

    /**
     * 同じ約定日の中の順序：始値 → 終値。同じ時刻なら売り → 買い（docs/03 §3.1）
     *
     * @param  list<array<string, mixed>>  $orders
     * @return list<array<string, mixed>>
     */
    private function sortOrders(array $orders): array
    {
        $key = fn ($o) => ($o['timing'] === BacktestCondition::TIMING_OPEN ? 0 : 2) + ($o['side'] === 'sell' ? 0 : 1);
        // 同じ順位の注文は作った順を保つ（PHP 8 の usort は安定ソート）
        usort($orders, fn ($a, $b) => $key($a) <=> $key($b));

        return $orders;
    }

    /** 保有を売却（または上場廃止で決済）して損益を確定する */
    private function close(int $lotId, string $side, ?string $decisionDate, string $executionDate, ?string $timing, string $price, ?array $reason): void
    {
        $lot = $this->lots[$lotId];
        $pnl = bcmul(bcsub($price, $lot['price'], Num::SCALE), (string) $lot['quantity'], Num::SCALE);
        $this->realized = bcadd($this->realized, $pnl, Num::SCALE);

        $this->record($side, [
            'code' => $lot['code'], 'decision_date' => $decisionDate, 'timing' => $timing, 'reason' => $reason,
        ], $executionDate, $price, $lot['quantity'], $pnl, $lot['trade']);
        unset($this->lots[$lotId]);
    }

    /**
     * 売買イベントを記録し、その番号を返す
     *
     * @param  array<string, mixed>  $order
     */
    private function record(string $side, array $order, string $executionDate, ?string $price, int $quantity, ?string $pnl, ?int $buyTrade): int
    {
        $this->trades[] = [
            'side' => $side,
            'code' => $order['code'],
            'decision_date' => $order['decision_date'],
            'execution_date' => $executionDate,
            'timing' => $order['timing'],
            'price' => $price,
            'quantity' => $quantity,
            'pnl' => $pnl,
            'reason' => $order['reason'],
            'buy_trade' => $buyTrade,
        ];

        return count($this->trades) - 1;
    }

    /** 評価損益 ＝ 保有ごとの (直近の終値 − 買付価格) × 株数 の合計 */
    private function unrealized(): string
    {
        $sum = '0';
        foreach ($this->lots as $lot) {
            $diff = bcsub($this->lastClose[$lot['code']], $lot['price'], Num::SCALE);
            $sum = bcadd($sum, bcmul($diff, (string) $lot['quantity'], Num::SCALE), Num::SCALE);
        }

        return $sum;
    }

    /** @return list<array<string, mixed>> */
    private function holdingsAtEnd(): array
    {
        return array_values(array_map(fn ($lot) => [
            'code' => $lot['code'],
            'buy_trade' => $lot['trade'],
            'buy_date' => $lot['date'],
            'quantity' => $lot['quantity'],
            'buy_price' => $lot['price'],
            'last_close' => $this->lastClose[$lot['code']],
            'unrealized' => bcmul(bcsub($this->lastClose[$lot['code']], $lot['price'], Num::SCALE), (string) $lot['quantity'], Num::SCALE),
        ], $this->lots));
    }

    /**
     * 集計値。取引回数は売却（上場廃止決済を含む）で確定した取引の数。勝ち・負けは損益の正負で数える（0 円はどちらにも数えない）
     *
     * @param  list<array<string, mixed>>  $daily
     * @return array<string, mixed>
     */
    private function summary(array $daily): array
    {
        $closed = array_filter($this->trades, fn ($t) => in_array($t['side'], ['sell', 'delist'], true));
        $last = end($daily) ?: ['cumulative_pnl' => '0', 'realized_cum' => '0', 'unrealized' => '0'];

        return [
            'final_cumulative_pnl' => $last['cumulative_pnl'],
            'realized_pnl' => $last['realized_cum'],
            'unrealized_pnl' => $last['unrealized'],
            'trade_count' => count($closed),
            'win_count' => count(array_filter($closed, fn ($t) => bccomp($t['pnl'], '0', Num::SCALE) > 0)),
            'loss_count' => count(array_filter($closed, fn ($t) => bccomp($t['pnl'], '0', Num::SCALE) < 0)),
            'missed_buy_count' => $this->missedBuyCount,
            'missed_buy_days' => $this->missedBuyDays,
        ];
    }
}

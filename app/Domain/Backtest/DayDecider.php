<?php

namespace App\Domain\Backtest;

/**
 * 判断日 1 日分の売り判定と買い判定（docs/03 §4）。DB を知らない純粋な PHP クラス。
 * バックテスト（BacktestEngine）と本番の夕方の判定（V2、ConditionDecision）の両方がこのクラスを使い、
 * 判断がずれないようにする（2026-11-24、売買ルールで自動運用する改修）。
 *
 * 入力：その日までの終値の履歴（銘柄ごと）・その日の値・持ち株。出力：翌営業日に約定する注文
 */
final class DayDecider
{
    private readonly Screener $screener;

    private readonly SellJudge $sellJudge;

    public function __construct(private readonly BacktestCondition $condition)
    {
        $this->screener = new Screener($condition);
        $this->sellJudge = new SellJudge($condition);
    }

    /**
     * 判断の日かどうか（2026-11-24 に週末だけを追加）。
     * 毎日：いつも。月末だけ：次の営業日が別の月（次の営業日がなければ判断の日とみなす）。週末だけ：次の営業日が別の週（月曜始まり）
     */
    public static function isDecisionDay(string $frequency, string $date, ?string $nextTradingDay): bool
    {
        if ($frequency === BacktestCondition::DECISION_DAILY || $nextTradingDay === null) {
            return true;
        }

        return $frequency === BacktestCondition::DECISION_WEEK_END
            ? date('o-W', strtotime($nextTradingDay)) !== date('o-W', strtotime($date))
            : substr($nextTradingDay, 0, 7) !== substr($date, 0, 7);
    }

    /**
     * @param  string  $d  判断日
     * @param  int  $dayNumber  判断日が営業日の並びの何番目か（履歴の push に渡した番号と同じ数え方）
     * @param  array<string, PriceHistory>  $histories  銘柄コード => 判断日までの履歴（対象銘柄のみ）
     * @param  array<string, array<string, ?string>>  $quotes  判断日の値（close・raw_close・eligible など）
     * @param  array<int|string, array{code: string, quantity: int, peak: string, day: int, price?: string}>  $lots  持ち株（買い 1 回ごと）。day は買った日の番号、price は買値（余ったお金で株数を足すときに使う）
     * @param  bool  $withCandidates  通過銘柄と買いの判定（CSV 出力用）も返すか
     * @param  string  $realized  これまでの確定損益（余ったお金で株数を足すときに使う）
     * @return array{orders: list<array<string, mixed>>, missed: int, candidates: list<array<string, mixed>>|null}
     *   orders：翌営業日の注文（売り → 買いの順）、missed：枠がいっぱいで買えなかった銘柄の数
     */
    public function decide(string $d, int $dayNumber, array $histories, array $quotes, array $lots, bool $withCandidates = false, string $realized = '0'): array
    {
        // その日に対象の市場でなかった銘柄（eligible＝false）は、ランキングに入れない（2026-11-18、その日の市場区分で絞る）
        $hasData = fn (string $code) => ($quotes[$code]['close'] ?? null) !== null && ($quotes[$code]['eligible'] ?? true);

        // ランキングの母集団：判断日にデータがある対象銘柄（売り A の順位もこの母集団。暫定 T1）
        $pool = array_filter($histories, fn ($code) => $hasData((string) $code), ARRAY_FILTER_USE_KEY);
        // 株価の範囲を先に・調整前の終値で当てる（2026-11-19、第4弾）
        $rawPrice = $this->condition->priceFilter === BacktestCondition::PRICE_BEFORE_RAW;
        if ($rawPrice) {
            // 持っている株は上限を超えても残す条件（2026-11-28、ルール G2）。下限は持ち株にも当てる。持ち株は買いで飛ばすので、新しく買うのは上限以下だけ
            $held = $this->condition->holdOverMax ? array_flip(array_map(fn ($lot) => (string) $lot['code'], array_values($lots))) : [];
            $pool = array_filter($pool, function ($code) use ($quotes, $held) {
                $raw = $quotes[$code]['raw_close'] ?? null;

                return $raw !== null && (isset($held[$code]) || Num::compare($raw, (string) $this->condition->priceMax) <= 0)
                    && ($this->condition->priceMin === null || Num::compare($raw, (string) $this->condition->priceMin) >= 0);
            }, ARRAY_FILTER_USE_KEY);
        }
        // 下位○%を外す（市場の営業日で数えた物差し。2026-11-19、第4弾）
        $factors = [];
        $cut = [];
        if ($this->condition->usesCut()) {
            foreach ($this->condition->cutFactors as $factor) {
                foreach ($pool as $code => $history) {
                    $factors[$factor][(string) $code] = match ($factor) {
                        BacktestCondition::CUT_HIGH52 => $history->high52($dayNumber),
                        BacktestCondition::CUT_MOM12_1 => $history->momentum12_1($dayNumber),
                        BacktestCondition::CUT_VOL60 => $history->volatility60($dayNumber),
                        default => $history->return1m($dayNumber),
                    };
                }
            }
            $cut = BottomCut::excluded($factors, $this->condition->cutPct, BacktestCondition::CUT_FROM_TOP);
            $pool = array_diff_key($pool, $cut);
        }
        $ranking = $this->screener->rank($pool, $dayNumber);
        $rankByCode = array_column($ranking, 'rank', 'code');

        // 売り判定
        $orders = [];
        $keptCodes = [];
        foreach ($lots as $lotId => $lot) {
            // 判断日にデータがない保有銘柄は判定しない（データなし＝圏外で売らない：暫定 T9）
            $reasons = $hasData($lot['code'])
                ? $this->sellJudge->judge($histories[$lot['code']], $rankByCode[$lot['code']] ?? null, $lot['peak'], $dayNumber - $lot['day'])
                : null;
            if ($reasons === null) {
                $keptCodes[$lot['code']] = true;

                continue;
            }
            $orders[] = [
                'side' => 'sell', 'code' => $lot['code'], 'lot' => $lotId, 'timing' => $this->condition->sellTiming,
                'decision_date' => $d, 'quantity' => $lot['quantity'], 'reason' => ['groups' => $reasons],
            ];
        }

        // 空き枠 ＝ 目標保有銘柄数 −（保有数 − 売りが決まった数）
        $free = $this->condition->targetHoldings - (count($lots) - count($orders));
        $budget = (string) $this->condition->budgetPerStock();
        // 余ったお金で株数を足すルールでは、お金が減ったときに持っているお金を超えて買わないよう、
        // 1 銘柄の予算を「残り ÷ 空いた枠の数」までにする（2026-11-27、検証担当の指摘・利用者 OK）
        $cash = $this->condition->fillCash ? $this->cashBeforeBuys($orders, $lots, $quotes, $realized) : null;
        if ($cash !== null && $free > 0) {
            $limit = Num::compare($cash, '0') > 0 ? bcdiv($cash, (string) $free, 0) : '0';
            $budget = Num::compare($limit, $budget) < 0 ? $limit : $budget;
        }

        $skipped = []; // 銘柄コード => 買わなかった理由（CSV 出力用）
        $missed = 0; // 枠がいっぱいで買えなかった銘柄の数（成績の指標用）
        foreach ($ranking as $stock) {
            $code = $stock['code'];
            $close = $quotes[$code]['close'];
            // 保有を続ける銘柄・価格条件外は飛ばす（順位は変えない）。
            // 枠が埋まった後も、残りの銘柄に理由を付けるために回し続ける（保有中・価格条件外を優先して付ける）。
            // 「枠がいっぱいで買えなかった件数」を数えるのと、CSV 出力に使う
            // 株価の範囲を先に当てた条件では、並べた後の範囲の確かめはしない
            $reason = match (true) {
                isset($keptCodes[$code]) => BacktestEngine::SKIP_HELD,
                ! $rawPrice && Num::compare($close, (string) $this->condition->priceMax) > 0 => BacktestEngine::SKIP_PRICE_OVER,
                ! $rawPrice && $this->condition->priceMin !== null && Num::compare($close, (string) $this->condition->priceMin) < 0 => BacktestEngine::SKIP_PRICE_UNDER,
                $free <= 0 => BacktestEngine::SKIP_NO_SLOT,
                default => null,
            };
            if ($reason !== null) {
                $skipped[$code] = $reason;
                if ($reason === BacktestEngine::SKIP_NO_SLOT) {
                    $missed++;
                }

                continue;
            }

            // 株数 ＝ 100 × floor(予算 ÷ (終値 × 100))
            $quantity = 100 * (int) bcdiv($budget, bcmul($close, '100', Num::SCALE), 0);
            if ($quantity <= 0) {
                $skipped[$code] = BacktestEngine::SKIP_ZERO_QUANTITY;

                continue;
            }

            $orders[] = [
                'side' => 'buy', 'code' => $code, 'timing' => $this->condition->buyTiming,
                'decision_date' => $d, 'quantity' => $quantity,
                'reason' => [
                    'rank' => $stock['rank'],
                    'score' => $stock['score'],
                    'rates' => array_map(fn ($rate) => Num::round($rate, 3), $stock['rates']),
                ] + ($stock['volume_ratio'] === null ? [] : ['volume_ratio' => Num::round($stock['volume_ratio'], 2)])
                  + (($stock['volatility'] ?? null) === null ? [] : ['volatility' => Num::round($stock['volatility'], 2)]),
            ];
            $free--;
        }
        if ($cash !== null) {
            $this->fillCash($orders, $quotes, $cash);
        }

        $candidates = null;
        if ($withCandidates) {
            // 下位を外す条件では、物差しの値と外した銘柄も渡す（DB 集計と突き合わせるため。外した銘柄は順位なし）
            $extra = fn (string $code) => $factors === [] ? [] : [
                'raw_close' => $quotes[$code]['raw_close'] ?? null,
                'factors' => array_map(fn ($byCode) => $byCode[$code] ?? null, $factors),
                'turnover_avg' => $this->condition->usesTurnoverAverage()
                    ? $histories[$code]->turnoverAverage($dayNumber, (int) $this->condition->scorePeriod, BacktestCondition::turnoverMinDays((int) $this->condition->scorePeriod))
                    : null,
                'cut_by' => $cut[$code] ?? [],
            ];
            $candidates = array_map(fn ($stock) => $stock + [
                'close' => $quotes[$stock['code']]['close'],
                'decision' => isset($skipped[$stock['code']]) ? 'skip' : 'buy',
                'skip_reason' => $skipped[$stock['code']] ?? null,
            ] + $extra($stock['code']), $ranking);
            foreach (array_keys($cut) as $code) {
                $candidates[] = ['code' => (string) $code, 'rank' => null, 'score' => null, 'rates' => [], 'volume_ratio' => null, 'volatility' => null,
                    'close' => $quotes[$code]['close'], 'decision' => 'cut', 'skip_reason' => null] + $extra((string) $code);
            }
        }

        return ['orders' => $orders, 'missed' => $missed, 'candidates' => $candidates];
    }

    /**
     * 新しい買いの前の残りのお金（2026-11-27、第5弾のルール G）。判断の時点の見積もりなので、売る株は判断日の終値で数える
     * （夕方には翌朝の始値が分からない。バックテストも同じ数え方にして、本番とずれないようにする）。
     * 残り ＝ 運用額 ＋ 確定損益 − 売る前の全部の持ち株の買値の合計 ＋ 売る株の代金。
     * 売る株の買値も引いてから、売った代金を足す（売る株の買値を引き忘れると、お金を多く数えてしまう）
     *
     * @param  list<array<string, mixed>>  $orders  売りの注文（買いはまだ入っていない）
     * @param  array<int|string, array<string, mixed>>  $lots
     * @param  array<string, array<string, ?string>>  $quotes
     */
    private function cashBeforeBuys(array $orders, array $lots, array $quotes, string $realized): string
    {
        $cash = bcadd((string) $this->condition->capital, $realized, Num::SCALE);
        foreach ($lots as $lot) {
            $cash = bcsub($cash, bcmul($lot['price'], (string) $lot['quantity'], Num::SCALE), Num::SCALE);
        }
        foreach ($orders as $o) {
            $cash = bcadd($cash, bcmul($quotes[$o['code']]['close'], (string) $o['quantity'], Num::SCALE), Num::SCALE);
        }

        return $cash;
    }

    /**
     * 余ったお金で株数を足す（2026-11-27、第5弾のルール G）。新しい買いの代金（判断日の終値 × 株数）を残りから引き、
     * その日に買う銘柄へ、順位の順に 100 株ずつ（判断日の終値 × 100）、足せなくなるまで何周も足す
     *
     * @param  list<array<string, mixed>>  $orders  売り → 買いの順の注文（買いの株数を書き換える）
     * @param  array<string, array<string, ?string>>  $quotes
     * @param  string  $cash  新しい買いの前の残りのお金（cashBeforeBuys）
     */
    private function fillCash(array &$orders, array $quotes, string $cash): void
    {
        $buys = array_keys(array_filter($orders, fn ($o) => $o['side'] === 'buy'));
        foreach ($buys as $i) {
            $cash = bcsub($cash, bcmul($quotes[$orders[$i]['code']]['close'], (string) $orders[$i]['quantity'], Num::SCALE), Num::SCALE);
        }
        do {
            $added = false;
            foreach ($buys as $i) {
                $unit = bcmul($quotes[$orders[$i]['code']]['close'], '100', Num::SCALE);
                if (Num::compare($cash, $unit) >= 0) {
                    $orders[$i]['quantity'] += 100;
                    $orders[$i]['reason']['filled'] = ($orders[$i]['reason']['filled'] ?? 0) + 100;
                    $cash = bcsub($cash, $unit, Num::SCALE);
                    $added = true;
                }
            }
        } while ($added);
    }
}

<?php

namespace App\Domain\Backtest;

/**
 * バックテストで使う条件（docs/02）。
 * DB のモデルではなく、結果に保存したスナップショット（配列）から作る値オブジェクト。
 * これにより、エンジンは DB を知らずに単体テストでき、条件を後から編集しても過去の結果を再現できる。
 */
final class BacktestCondition
{
    public const TIMING_OPEN = 'open';

    public const TIMING_CLOSE = 'close';

    /** 点数の元：MA 上昇率 × 評価係数の合計（今まで） */
    public const SCORE_MA_RATE = 'ma_rate';

    /** 点数の元：出来高倍率 */
    public const SCORE_VOLUME_RATIO = 'volume_ratio';

    /** 点数の元：MA(N) 1 本の上昇率（N は scorePeriod。買い条件の MA になくてもよい） */
    public const SCORE_MA_SINGLE = 'ma_single';

    /** 点数の元：前日比 */
    public const SCORE_CHANGE_RATE = 'change_rate';

    /** 点数の元：値動きの大きさ（N 日は scorePeriod） */
    public const SCORE_VOLATILITY = 'volatility';

    /** 点数の元：売買代金（daily_quotes.turnover_value。分割の調整をしない値） */
    public const SCORE_TURNOVER = 'turnover';

    /** 並べ方の向き：高い順（今まで）／低い順 */
    public const ORDER_DESC = 'desc';

    public const ORDER_ASC = 'asc';

    /** 判断の日：毎日（今まで）／月末だけ（その月の最後の営業日。2026-11-19、第4弾） */
    public const DECISION_DAILY = 'daily';

    public const DECISION_MONTH_END = 'month_end';

    /** 判断の日：その週の最後の営業日だけ（2026-11-24） */
    public const DECISION_WEEK_END = 'week_end';

    /** 下位を外す物差し（市場全体の営業日で数える。2026-11-19、第4弾） */
    public const CUT_HIGH52 = 'high52';

    public const CUT_MOM12_1 = 'mom12_1';

    public const CUT_RET1M = 'ret1m';

    /** 値動きの大きさ 60 日（市場の営業日で数える）。この物差しだけ上から外す（2026-11-27、第5弾のルール G） */
    public const CUT_VOL60 = 'vol60';

    public const CUT_FACTORS = [self::CUT_HIGH52, self::CUT_MOM12_1, self::CUT_RET1M, self::CUT_VOL60];

    /** 上から（値の高い方から）外す物差し */
    public const CUT_FROM_TOP = [self::CUT_VOL60];

    /** 株価の範囲の当て方：並べた後に調整後の終値で（今まで）／並べる前に調整前の終値で（2026-11-19、第4弾） */
    public const PRICE_AFTER_ADJUSTED = 'after_adjusted';

    public const PRICE_BEFORE_RAW = 'before_raw';

    /** 売買代金の N 日平均に要る、値がある日の数（N の 4 分の 3。20 日なら 15 日、60 日なら 45 日） */
    public static function turnoverMinDays(int $n): int
    {
        return intdiv($n * 3, 4);
    }

    /** 点数の元を出来高倍率にして、出来高倍率の条件を使わないときの期間（daily_metrics.volume_ratio と同じ 20 日） */
    public const DEFAULT_VOLUME_PERIOD = 20;

    /** 上下関係・抜け条件で「株価（調整後終値）」を表す値。MA は期間の数字で表す */
    public const PRICE = 'price';

    /**
     * @param  list<array{period: int, min_rate: ?string, max_rate: ?string, weight: string}>  $buyMas  min_rate は下限（含む）、max_rate は上限（含まない）。どちらも、なければ null
     * @param  list<array{a: int|string, b: int|string}>  $buyRelations  a > b（a・b は MA の期間か PRICE）
     * @param  list<array{x: int|string, y: int|string, days: int}>  $buyCrosses  X が Y を上に抜けてから days 日以内
     * @param  string|null  $sellTrailingPct  売り D の下げ幅 Y%（D が OFF なら null）
     * @param  int|null  $sellTimeDays  売り E の日数 N（E が OFF なら null）
     * @param  string|null  $sellTakeProfitPct  売り F の利確 X%（F が OFF か空欄なら null）
     * @param  string|null  $sellStopLossPct  売り F の損切り Y%（F が OFF か空欄なら null）
     * @param  array{period: int, days: int}|null  $buyBreakout  高値を初めて更新してから days 日以内（使わなければ null）
     * @param  array{period: int, min_ratio: ?string}|null  $buyVolume  出来高倍率（期間 M と最低倍率。使わなければ null）
     * @param  array{period: int, min: ?string, max: ?string}|null  $buyVolatility  値動きの大きさ（直近 N 日の前日比の標準偏差の下限・上限。使わなければ null）
     * @param  string  $scoreSource  点数の元（SCORE_*）
     * @param  int|null  $scorePeriod  点数の元が MA 1 本なら MA の期間、値動きの大きさなら日数。それ以外は null
     * @param  string  $scoreOrder  並べ方の向き（ORDER_DESC：高い順 / ORDER_ASC：低い順）
     * @param  int|null  $sellRankN  売り A の保持順位（A が OFF なら null）
     * @param  list<array{period: int, threshold: string}>  $sellMaChanges  売り B（OFF なら空）
     * @param  list<array{a: int, b: int}>  $sellCrosses  売り C：MA(a) < MA(b)（OFF なら空）
     * @param  bool  $fillCash  余ったお金で株数を足すか（2026-11-27）
     * @param  bool  $holdOverMax  持っている株は株価の上限を超えても並べる対象に残すか（株価の範囲を先に調整前で当てるときだけ効く。2026-11-28）
     */
    public function __construct(
        public readonly int $capital,
        public readonly int $targetHoldings,
        public readonly string $buyTiming,
        public readonly string $sellTiming,
        public readonly array $buyMas,
        public readonly array $buyRelations,
        public readonly int $priceMax,
        public readonly ?int $priceMin,
        public readonly ?int $sellRankN,
        public readonly array $sellMaChanges,
        public readonly array $sellCrosses,
        public readonly array $buyCrosses = [],
        public readonly ?string $sellTrailingPct = null,
        public readonly ?int $sellTimeDays = null,
        public readonly ?string $sellTakeProfitPct = null,
        public readonly ?string $sellStopLossPct = null,
        public readonly ?array $buyBreakout = null,
        public readonly ?array $buyVolume = null,
        public readonly string $scoreSource = self::SCORE_MA_RATE,
        public readonly ?array $buyVolatility = null,
        public readonly ?int $scorePeriod = null,
        public readonly string $scoreOrder = self::ORDER_DESC,
        public readonly string $decisionFrequency = self::DECISION_DAILY,
        public readonly array $cutFactors = [],
        public readonly ?string $cutPct = null,
        public readonly string $priceFilter = self::PRICE_AFTER_ADJUSTED,
        public readonly bool $fillCash = false,
        public readonly bool $holdOverMax = false,
    ) {}

    /** @param  array<string, mixed>  $snapshot  SimulationCondition::toSnapshot() の形 */
    public static function fromSnapshot(array $snapshot): self
    {
        // 株価は 'price' のまま、MA は期間を数字にそろえる
        $line = fn ($v) => $v === self::PRICE ? self::PRICE : (int) $v;

        return new self(
            capital: (int) $snapshot['capital'],
            targetHoldings: (int) $snapshot['target_holdings'],
            buyTiming: $snapshot['buy_timing'],
            sellTiming: $snapshot['sell_timing'],
            // 上限（max_rate）より前に保存したスナップショットには項目が無い：上限なしとして読む
            buyMas: array_map(fn ($m) => [
                // 下限は空欄にできる（下限なし）。前のスナップショットには必ず入っている
                'period' => (int) $m['period'], 'min_rate' => isset($m['min_rate']) && $m['min_rate'] !== '' ? (string) $m['min_rate'] : null,
                'max_rate' => isset($m['max_rate']) && $m['max_rate'] !== '' ? (string) $m['max_rate'] : null, 'weight' => (string) $m['weight'],
            ], $snapshot['buy_mas']),
            buyRelations: array_map(fn ($r) => ['a' => $line($r['a']), 'b' => $line($r['b'])], $snapshot['buy_relations'] ?? []),
            priceMax: (int) $snapshot['price_max'],
            priceMin: isset($snapshot['price_min']) ? (int) $snapshot['price_min'] : null,
            sellRankN: ($snapshot['sell_rank_enabled'] ?? false) ? (int) $snapshot['sell_rank_n'] : null,
            sellMaChanges: ($snapshot['sell_ma_change_enabled'] ?? false)
                ? array_map(fn ($c) => ['period' => (int) $c['period'], 'threshold' => (string) $c['threshold']], $snapshot['sell_ma_changes'])
                : [],
            sellCrosses: ($snapshot['sell_cross_enabled'] ?? false)
                ? array_map(fn ($c) => ['a' => (int) $c['a'], 'b' => (int) $c['b']], $snapshot['sell_crosses'])
                : [],
            // この項目より前に保存したスナップショットには buy_crosses が無い：条件なしとして読む
            buyCrosses: array_map(fn ($c) => ['x' => $line($c['x']), 'y' => $line($c['y']), 'days' => (int) $c['days']], $snapshot['buy_crosses'] ?? []),
            // 売り D・E・F より前に保存したスナップショットには項目が無い：OFF として読む
            sellTrailingPct: ($snapshot['sell_trailing_enabled'] ?? false) ? (string) $snapshot['sell_trailing_pct'] : null,
            sellTimeDays: ($snapshot['sell_time_enabled'] ?? false) ? (int) $snapshot['sell_time_days'] : null,
            sellTakeProfitPct: ($snapshot['sell_bracket_enabled'] ?? false) && isset($snapshot['sell_take_profit_pct']) ? (string) $snapshot['sell_take_profit_pct'] : null,
            sellStopLossPct: ($snapshot['sell_bracket_enabled'] ?? false) && isset($snapshot['sell_stop_loss_pct']) ? (string) $snapshot['sell_stop_loss_pct'] : null,
            // 高値更新・出来高倍率・点数の元より前に保存したスナップショットには項目が無い：使わない／今までの点数として読む
            buyBreakout: isset($snapshot['buy_breakout'])
                ? ['period' => (int) $snapshot['buy_breakout']['period'], 'days' => (int) $snapshot['buy_breakout']['days']]
                : null,
            buyVolume: isset($snapshot['buy_volume'])
                ? ['period' => (int) $snapshot['buy_volume']['period'], 'min_ratio' => isset($snapshot['buy_volume']['min_ratio']) ? (string) $snapshot['buy_volume']['min_ratio'] : null]
                : null,
            scoreSource: $snapshot['score_source'] ?? self::SCORE_MA_RATE,
            // 値動きの大きさより前に保存したスナップショットには項目が無い：使わない
            buyVolatility: isset($snapshot['buy_volatility']) ? [
                'period' => (int) $snapshot['buy_volatility']['period'],
                'min' => isset($snapshot['buy_volatility']['min']) ? (string) $snapshot['buy_volatility']['min'] : null,
                'max' => isset($snapshot['buy_volatility']['max']) ? (string) $snapshot['buy_volatility']['max'] : null,
            ] : null,
            // 並べ方の期間・向きより前に保存したスナップショットには項目が無い：今までどおり高い順
            scorePeriod: isset($snapshot['score_period']) ? (int) $snapshot['score_period'] : null,
            scoreOrder: $snapshot['score_order'] ?? self::ORDER_DESC,
            // 判断の日・下位を外す・株価の範囲の当て方より前に保存したスナップショットには項目が無い：今までどおり
            decisionFrequency: $snapshot['decision_frequency'] ?? self::DECISION_DAILY,
            cutFactors: array_values($snapshot['cut_factors'] ?? []),
            cutPct: isset($snapshot['cut_pct']) && $snapshot['cut_pct'] !== '' ? (string) $snapshot['cut_pct'] : null,
            priceFilter: $snapshot['price_filter'] ?? self::PRICE_AFTER_ADJUSTED,
            // 余ったお金で株数を足すより前に保存したスナップショットには項目が無い：足さない
            fillCash: (bool) ($snapshot['fill_cash'] ?? false),
            // 上限を超えても持つより前に保存したスナップショットには項目が無い：今までどおり
            holdOverMax: (bool) ($snapshot['hold_over_max'] ?? false),
        );
    }

    /** 下位を外すか（物差しが 1 つ以上で、割合が 0 より大きい） */
    public function usesCut(): bool
    {
        return $this->cutFactors !== [] && $this->cutPct !== null && bccomp($this->cutPct, '0', 6) > 0;
    }

    /** 売買代金の N 日平均で並べるか（N は scorePeriod。空なら判断日 1 日の売買代金） */
    public function usesTurnoverAverage(): bool
    {
        return $this->scoreSource === self::SCORE_TURNOVER && $this->scorePeriod !== null;
    }

    /** 市場の営業日で数える値に要る日数（52 週高値・12-1 は 252 日、1 か月は 21 日、値動き 60 日は 61 日、売買代金の平均は N 日）。使わなければ 0 */
    public function dayWindow(): int
    {
        $cut = $this->usesCut() ? $this->cutFactors : [];

        return max(
            array_intersect($cut, [self::CUT_HIGH52, self::CUT_MOM12_1]) !== [] ? 253 : 0,
            in_array(self::CUT_RET1M, $cut, true) ? 22 : 0,
            in_array(self::CUT_VOL60, $cut, true) ? 61 : 0,
            $this->usesTurnoverAverage() ? (int) $this->scorePeriod : 0,
        );
    }

    /** 売り F（利確・損切り）を使うか */
    public function usesBracket(): bool
    {
        return $this->sellTakeProfitPct !== null || $this->sellStopLossPct !== null;
    }

    public function budgetPerStock(): int
    {
        return Budget::perStock($this->capital, $this->targetHoldings);
    }

    /**
     * 計算が必要な MA 期間（買い MA・売り B・売り C の和集合）
     *
     * @return list<int>
     */
    public function periods(): array
    {
        $periods = array_merge(
            array_column($this->buyMas, 'period'),
            array_column($this->sellMaChanges, 'period'),
            array_column($this->sellCrosses, 'a'),
            array_column($this->sellCrosses, 'b'),
            $this->scoreSource === self::SCORE_MA_SINGLE ? [$this->scorePeriod] : [],
        );
        $periods = array_values(array_unique($periods));
        sort($periods);

        return $periods;
    }

    /**
     * 遡り日数 L ＝ 最大の MA 期間 ＋ 1（前日の MA を出すため。docs/03 §2.2）。
     * 抜け条件があれば、開始日に「○日前に抜けた」も判定できるよう ＋ 1 の代わりに ＋ 最大の○日にする。
     * 高値更新は「期間 N ＋ ○日」、出来高倍率は「期間 M」の日数が開始日より前に必要なので、そのうち大きいほう
     */
    public function lookbackDays(): int
    {
        return max(
            max([0, ...$this->periods()]) + max([1, ...array_column($this->buyCrosses, 'days')]),
            // 市場の営業日で数える値：判断日を含めて N 日（52 週高値・12-1 は 252 営業日前の値が要る）
            max(0, $this->dayWindow() - 1),
            $this->buyBreakout === null ? 0 : $this->buyBreakout['period'] + $this->buyBreakout['days'],
            $this->volumePeriod() ?? 0,
            // 値動き・前日比：N 日分の前日比 ＝ N + 1 本の終値
            $this->changeWindow(),
        );
    }

    /** 銘柄ごとの履歴（PriceHistory）を、この条件の判定に必要な設定で作る */
    public function newHistory(): PriceHistory
    {
        return new PriceHistory($this->periods(), $this->buyCrosses, $this->buyBreakout['period'] ?? null, $this->volumePeriod(), $this->changeWindow(), $this->dayWindow());
    }

    /** 出来高倍率の期間 M：条件で使えばその期間、並べ方だけで使うなら 20 日、どちらでもなければ null */
    public function volumePeriod(): ?int
    {
        return $this->buyVolume['period']
            ?? ($this->scoreSource === self::SCORE_VOLUME_RATIO ? self::DEFAULT_VOLUME_PERIOD : null);
    }

    /** 直近何日分の前日比を持つか（値動きの条件・並べ方で使う最大の日数。前日比で並べるなら最低 1） */
    public function changeWindow(): int
    {
        return max(
            $this->buyVolatility['period'] ?? 0,
            $this->scoreSource === self::SCORE_VOLATILITY ? (int) $this->scorePeriod : 0,
            $this->scoreSource === self::SCORE_CHANGE_RATE ? 1 : 0,
        );
    }

    /** 点数を小数第 2 位で切り捨てる並べ方か（今までの 2 つ。新しい並べ方は DB と並びを合わせるため切り捨てない） */
    public function truncatesScore(): bool
    {
        return in_array($this->scoreSource, [self::SCORE_MA_RATE, self::SCORE_VOLUME_RATIO], true);
    }

    /** 計算が必要な最大の MA 期間（遡り日数の案内用） */
    public function maxPeriod(): int
    {
        return max([0, ...$this->periods()]);
    }
}

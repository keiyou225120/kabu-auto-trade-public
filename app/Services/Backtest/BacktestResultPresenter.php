<?php

namespace App\Services\Backtest;

use App\Domain\Backtest\BacktestCondition;
use App\Domain\Backtest\MarketAverage;
use App\Domain\Backtest\Num;
use App\Domain\Backtest\PerformanceStats;
use App\Domain\MarketData\Decimal;
use App\Models\BacktestRun;
use App\Models\BacktestTrade;
use App\Models\FetchDate;
use App\Models\Stock;
use App\Support\Format;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * 結果詳細（S7）と個別銘柄チャート（S8）に出すデータを組み立てる（docs/04 §9〜10）。
 * 画面ごとの集計・整形をコントローラから切り離し、Blade と JS にはそのまま使える配列を渡す。
 */
final class BacktestResultPresenter
{
    public function __construct(private readonly TradeReasonFormatter $reasons) {}

    /** 売買イベント一覧の 1 ページの件数 */
    public const EVENTS_PER_PAGE = 50;

    /** 売買イベントの並べ替えに使える列（?sort= の値 => 列）。保有日数（holding_days）は events() の中で別に扱う */
    public const EVENT_SORTS = [
        'execution_date' => 'backtest_trades.execution_date',
        'code' => 'backtest_trades.code',
        'side' => 'backtest_trades.side',
        'quantity' => 'backtest_trades.quantity',
        'price' => 'backtest_trades.price',
        'pnl' => 'backtest_trades.pnl',
        'reason' => 'backtest_trades.reason',
    ];

    /**
     * 結果詳細のデータ。売買イベントはサーバー側で絞り込み・並び替え・ページ分けする（件数が数万になるため）
     *
     * @param  array{date?: ?string, q?: ?string, sort?: ?string, page?: ?int}  $filters
     *                                                                                    date＝約定日、q＝銘柄名・コード、sort＝pnl_desc（取引損益の大きい順）/ pnl_asc（小さい順）/ null（約定日順）
     * @return array<string, mixed>
     */
    public function detail(BacktestRun $run, array $filters = []): array
    {
        $holdings = $this->holdings($run);

        return [
            'condition' => $run->snapshotCondition(),
            'stats' => $this->stats($run, $holdings),
            'chart' => $this->chart($run),
            'events' => $this->events($run, $filters),
            'holdings' => $holdings,
        ];
    }

    /** プライム市場の市場コード（市場平均の比較に使う） */
    private const PRIME = '0111';

    /** 成績の指標（docs/03 §4.1：PF・勝率・平均利益・平均損失・最大ドローダウン、利回り・市場平均との差など） */
    /**
     * 成績の指標。結果詳細の画面と、結果 CSV のコマンド（backtest:results-csv）で同じ計算を使う
     *
     * @param  list<array<string, mixed>>|null  $holdings  終了時点の保有（holdings() の結果）。null ならここで読む
     */
    public function stats(BacktestRun $run, ?array $holdings = null): array
    {
        [$daily, $closed, $open] = $this->statsInputs($run, $holdings ?? $this->holdings($run));

        $stats = PerformanceStats::calculate(array_column($closed, 'pnl'), $daily)
            + PerformanceStats::extended($closed, $open, $this->businessDayIndex(), $daily->pluck('date')->all(), $run->final_cumulative_pnl ?? 0);

        $start = $daily->first()['date'] ?? null;
        $end = $daily->last()['date'] ?? null;
        $excess = fn (?string $rate) => $rate !== null && $stats['return_rate'] !== null ? bcsub($stats['return_rate'], $rate, Num::SCALE) : null;

        // 比べる相手（docs/03 §4.1）：対象（実行時に選んだ市場・銘柄セット）× 期間の等金額平均。
        // もう 1 つ、開始日の終値が条件の株価の下限〜上限に入る銘柄だけの平均も出す。プライム平均は参考として残す
        $codes = BacktestTarget::codes(BacktestTarget::ofRun($run));
        $condition = BacktestCondition::fromSnapshot($run->condition_snapshot);
        foreach ([
            'target' => $this->average($codes, $start, $end),
            'target_band' => $this->average($codes, $start, $end, $condition->priceMin, $condition->priceMax),
            'market' => $this->primeAverage($start, $end),
        ] as $key => $average) {
            $stats["{$key}_rate"] = $average['rate'];
            $stats["{$key}_count"] = $average['count'];
            $stats["{$key}_excess"] = $excess($average['rate']);
        }
        $stats['price_band'] = [$condition->priceMin, $condition->priceMax];
        // 月あたり（20 営業日あたり）＝ 値 ÷ 期間の営業日数 × 20（2026-11-11。期間の長さが違う結果どうしを比べるため。複利にはしない）
        $stats['business_days'] = $daily->count();
        $monthly = fn (?string $rate) => $rate === null || $daily->count() === 0 ? null : self::perMonth($rate, $daily->count());
        $stats['monthly_return'] = $monthly($stats['return_rate']);
        $stats['monthly_target_excess'] = $monthly($stats['target_excess']);
        $stats['excess_rate'] = $stats['market_excess'];
        $stats['missed_buy_count'] = $run->missed_buy_count;
        $stats['missed_buy_days'] = $run->missed_buy_days;

        return $stats;
    }

    /** 1 か月（20 営業日）あたりの値（%）：$rate ÷ 営業日数 × 20 */
    public static function perMonth(string $rate, int $businessDays): string
    {
        return bcdiv(bcmul($rate, '20', Num::SCALE), (string) $businessDays, Num::SCALE);
    }

    /**
     * 結果一覧で使う「使ったお金」と「利回り」だけを、成績の指標と同じ計算で出す（backtest_runs に保存する値）
     *
     * @return array{capital_used: ?string, return_rate: ?string}
     */
    public function returnSummary(BacktestRun $run): array
    {
        [$daily, $closed, $open] = $this->statsInputs($run, $this->holdings($run));
        $stats = PerformanceStats::extended($closed, $open, $this->businessDayIndex(), $daily->pluck('date')->all(), $run->final_cumulative_pnl ?? 0);

        return [
            'capital_used' => $stats['capital_used'] === null ? null : Num::round($stats['capital_used'], 6),
            'return_rate' => $stats['return_rate'] === null ? null : Num::round($stats['return_rate'], 6),
        ];
    }

    /**
     * 成績の指標の計算に使う、日ごとの累積損益・売却済みの取引・終了時点の保有
     *
     * @param  list<array<string, mixed>>  $holdings
     */
    private function statsInputs(BacktestRun $run, array $holdings): array
    {
        $daily = DB::table('backtest_daily')->where('backtest_run_id', $run->id)->orderBy('date')->get(['date', 'cumulative_pnl'])
            ->map(fn ($d) => ['date' => $d->date, 'cumulative_pnl' => $d->cumulative_pnl]);

        // 売却済み取引と、対応する買い（買った日・買った金額）
        $closed = DB::table('backtest_trades as s')->join('backtest_trades as b', 'b.id', '=', 's.buy_trade_id')
            ->where('s.backtest_run_id', $run->id)->whereIn('s.side', ['sell', 'delist'])
            ->orderBy('s.execution_date')->orderBy('s.id')
            ->get(['s.side', 's.execution_date', 's.pnl', 's.price', 's.reason', 's.quantity', 'b.execution_date as buy_date', 'b.price as buy_price'])
            ->map(fn ($t) => [
                'side' => $t->side, 'execution_date' => $t->execution_date, 'pnl' => $t->pnl, 'price' => $t->price,
                'buy_date' => $t->buy_date, 'buy_amount' => bcmul(Decimal::normalize($t->buy_price, 6), (string) $t->quantity, 6),
                'reason' => json_decode((string) $t->reason, true),
            ])->all();
        $open = array_map(fn ($h) => ['buy_date' => $h['buy_date'], 'buy_amount' => bcmul($h['buy_price'], (string) $h['quantity'], 6)], $holdings);

        return [$daily, $closed, $open];
    }

    /**
     * プライム平均の上昇率（等金額平均）：開始日にプライムの普通株を全銘柄同じ金額ずつ買い、終了日まで持った場合。
     * 開始日の終値で買い、終了日の終値（途中で上場廃止なら最後の終値）で評価する。開始日に株価がない銘柄は入れない
     *
     * @return array{rate: ?string, count: int}
     */
    private function primeAverage(?string $start, ?string $end): array
    {
        if ($start === null || $end === null) {
            return ['rate' => null, 'count' => 0];
        }

        // 同じ期間の結果をまとめて出すとき（結果 CSV）に、毎回読み直さないよう覚えておく
        return $this->primeAverages["{$start}:{$end}"] ??= $this->readPrimeAverage($start, $end);
    }

    /** @var array<string, array{rate: ?string, count: int}> 期間 => プライム平均 */
    private array $primeAverages = [];

    /** @return array{rate: ?string, count: int} */
    private function readPrimeAverage(string $start, string $end): array
    {
        // 一度でもプライム（再編より前は東証一部）だった普通株。上場廃止した銘柄も入る（2026-11-18）
        $codes = BacktestTarget::codes(BacktestTarget::markets([self::PRIME]));

        return $this->readAverage($codes, $start, $end, null, null);
    }

    /**
     * 対象の銘柄の等金額平均（プライム平均と同じ計算）。$priceMin・$priceMax を渡すと、開始日の終値がその範囲に入る銘柄だけで計算する
     * （範囲は開始日だけで決め、その後に範囲を出ても持ち続けた扱い）
     *
     * @param  list<string>  $codes
     * @return array{rate: ?string, count: int}
     */
    private function average(array $codes, ?string $start, ?string $end, ?int $priceMin = null, ?int $priceMax = null): array
    {
        if ($start === null || $end === null) {
            return ['rate' => null, 'count' => 0];
        }
        $key = md5(implode(',', $codes))."{$start}:{$end}:{$priceMin}:{$priceMax}";

        // 結果 CSV で同じ対象・期間の結果をまとめて出すとき、毎回読み直さないよう覚えておく
        return $this->averages[$key] ??= $this->readAverage($codes, $start, $end, $priceMin, $priceMax);
    }

    /** @var array<string, array{rate: ?string, count: int}> 対象・期間・株価の範囲 => 平均 */
    private array $averages = [];

    /**
     * @param  list<string>  $codes
     * @return array{rate: ?string, count: int}
     */
    private function readAverage(array $codes, string $start, string $end, ?int $priceMin, ?int $priceMax): array
    {
        [$startCloses, $endCloses] = $this->periodCloses($codes, $start, $end);
        $prices = [];
        foreach ($startCloses as $code => $close) {
            $value = Decimal::normalize($close, 6);
            if ($value !== null && (($priceMin !== null && bccomp($value, (string) $priceMin, 6) < 0) || ($priceMax !== null && bccomp($value, (string) $priceMax, 6) > 0))) {
                continue;
            }
            $prices[] = ['start' => $close, 'end' => $endCloses[$code] ?? null];
        }

        return MarketAverage::equalWeightReturn($prices);
    }

    /**
     * 対象の銘柄の、開始日の終値と、期間の最後の終値（終了日になければ期間内の直近の終値）。
     * 10 年分のデータでは「期間内の最後の日を銘柄ごとにまとめて探す」問い合わせが遅いので（2026-11-27、結果詳細が 30 秒で止まった）、
     * 終了日の終値をまとめて読み、終了日に値がない銘柄（上場廃止など）だけ 1 銘柄ずつ索引で探す。
     * 対象の平均と株価の範囲内の平均は同じ値を使うので、覚えておく
     *
     * @param  list<string>  $codes
     * @return array{0: array<string, mixed>, 1: array<string, mixed>} [開始日の終値, 最後の終値]（銘柄コード => 終値）
     */
    private function periodCloses(array $codes, string $start, string $end): array
    {
        return $this->periodCloses[md5(implode(',', $codes)).":{$start}:{$end}"] ??= (function () use ($codes, $start, $end) {
            $startCloses = [];
            $endCloses = [];
            foreach (array_chunk($codes, 500) as $chunk) {
                $startCloses += DB::table('daily_quotes')->whereIn('code', $chunk)->where('date', $start)->pluck('adj_close', 'code')->all();
                $endCloses += DB::table('daily_quotes')->whereIn('code', $chunk)->where('date', $end)->whereNotNull('adj_close')->pluck('adj_close', 'code')->all();
            }
            foreach (array_keys(array_diff_key($startCloses, $endCloses)) as $code) {
                $close = DB::table('daily_quotes')->where('code', $code)->whereBetween('date', [$start, $end])->whereNotNull('adj_close')
                    ->orderByDesc('date')->value('adj_close');
                if ($close !== null) {
                    $endCloses[$code] = $close;
                }
            }

            return [$startCloses, $endCloses];
        })();
    }

    /** @var array<string, array{0: array<string, mixed>, 1: array<string, mixed>}> 対象・期間 => [開始日の終値, 最後の終値] */
    private array $periodCloses = [];

    /** @return list<array<string, mixed>> 累積損益グラフ（1 日 1 点。累積損益（確定＋評価）と確定損益の 2 本） */
    private function chart(BacktestRun $run): array
    {
        $eventCounts = DB::table('backtest_trades')->where('backtest_run_id', $run->id)
            ->selectRaw('execution_date, count(*) as n')->groupBy('execution_date')->pluck('n', 'execution_date');

        return $run->daily()->orderBy('date')->get()->map(fn ($d) => [
            'date' => $d->date,
            'cumulative' => (int) Num::round(Decimal::normalize($d->cumulative_pnl, 6), 0),
            'realized' => (int) Num::round(Decimal::normalize($d->realized_cum, 6), 0), // 確定損益の累計（2 本目の線）
            'daily' => (int) Num::round(Decimal::normalize($d->daily_pnl, 6), 0),
            'events' => (int) ($eventCounts[$d->date] ?? 0),
        ])->all();
    }

    private function events(BacktestRun $run, array $filters): LengthAwarePaginator
    {
        $query = BacktestTrade::query()->where('backtest_trades.backtest_run_id', $run->id)
            ->leftJoin('stocks', 'stocks.code', '=', 'backtest_trades.code')
            ->select('backtest_trades.*', 'stocks.name as stock_name');

        if (! empty($filters['date'])) {
            $query->where('backtest_trades.execution_date', $filters['date']);
        }
        $numbers = new TradeNumbers($run->id);
        if (! empty($filters['q'])) {
            if (preg_match('/^\s*(?:#|No\.?)\s*(\d+)\s*$/iu', $filters['q'], $m)) {
                // 「#37」「No.37」：その No の買いと売り（数字だけは今までどおり銘柄コードとして探す）
                $buyId = $numbers->buyIdOf((int) $m[1]) ?? 0;
                $query->where(fn ($w) => $w->where('backtest_trades.id', $buyId)->orWhere('backtest_trades.buy_trade_id', $buyId));
            } else {
                $q = '%'.$filters['q'].'%';
                $query->where(fn ($w) => $w->where('backtest_trades.code', 'like', $q)->orWhere('stocks.name', 'like', $q));
            }
        }

        $sort = $filters['sort'] ?? null;
        $dir = ($filters['dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
        if ($sort === 'holding_days') {
            // 保有日数は画面で計算している値なので、並べ替えのときだけ SQL でも同じ数え方（買いの約定日の翌営業日から売りの約定日まで）をする
            $query->leftJoin('backtest_trades as buy', 'buy.id', '=', 'backtest_trades.buy_trade_id')
                ->selectRaw("CASE WHEN backtest_trades.side IN ('sell', 'delist') AND buy.id IS NOT NULL THEN (SELECT COUNT(*) FROM fetch_dates fd WHERE fd.status <> ? AND fd.date > buy.execution_date AND fd.date <= backtest_trades.execution_date) END AS holding_days_sort", [FetchDate::STATUS_HOLIDAY])
                ->orderByRaw('holding_days_sort IS NULL')->orderBy('holding_days_sort', $dir);
        } elseif ($sort !== null && isset(self::EVENT_SORTS[$sort])) {
            $column = self::EVENT_SORTS[$sort];
            // 値のない行（損益のない買い・見送りなど）は、どちらの向きでも最後に回す
            $query->orderByRaw("{$column} IS NULL")->orderBy($column, $dir);
        }
        $query->orderBy('backtest_trades.execution_date')->orderBy('backtest_trades.id');

        $page = $query->paginate(self::EVENTS_PER_PAGE)->withQueryString();

        // 保有日数：売り・上場廃止決済の行だけ、対応する買いの約定日から数えた営業日数
        $buyDates = BacktestTrade::whereIn('id', $page->getCollection()->pluck('buy_trade_id')->filter()->unique())->pluck('execution_date', 'id');
        $dayIndex = $this->businessDayIndex();

        $page->setCollection($page->getCollection()->map(function (BacktestTrade $t) use ($run, $buyDates, $dayIndex, $numbers) {
            $buyDate = $t->buy_trade_id ? ($buyDates[$t->buy_trade_id] ?? null) : null;
            $holdingDays = in_array($t->side, ['sell', 'delist'], true) && $buyDate !== null
                && isset($dayIndex[$t->execution_date], $dayIndex[$buyDate])
                ? $dayIndex[$t->execution_date] - $dayIndex[$buyDate]
                : null;

            return [
                'id' => $t->id,
                'no' => $numbers->of($t),
                'execution_date' => $t->execution_date,
                'holding_days' => $holdingDays,
                'code' => $t->code,
                'name' => $t->stock_name ?? '',
                'side' => $t->side,
                'side_label' => $t->sideLabel(),
                'quantity' => $t->quantity,
                'price' => $t->price,
                'pnl' => $t->pnl,
                'reason' => $this->reasons->format($t->side, $t->reason),
                // 個別チャートで約定日に青い縦線を引く
                'stock_url' => route('backtests.stock', [$run, $t->code, 'date' => $t->execution_date]),
            ];
        }));

        return $page;
    }

    /** @return array<string, int> 日付 => 営業日の通し番号（休場日を除く） */
    private function businessDayIndex(): array
    {
        return $this->dayIndex ??= FetchDate::where('status', '!=', FetchDate::STATUS_HOLIDAY)->orderBy('date')->pluck('date')->flip()->all();
    }

    /** @var array<string, int>|null */
    private ?array $dayIndex = null;

    /**
     * 終了時点の保有：売り・上場廃止決済で閉じていない買い
     *
     * @return list<array<string, mixed>>
     */
    private function holdings(BacktestRun $run): array
    {
        $closedBuyIds = DB::table('backtest_trades')->where('backtest_run_id', $run->id)
            ->whereIn('side', ['sell', 'delist'])->whereNotNull('buy_trade_id')->select('buy_trade_id');
        $open = BacktestTrade::where('backtest_run_id', $run->id)->where('side', 'buy')
            ->whereNotIn('id', $closedBuyIds)->orderBy('execution_date')->orderBy('id')->get();
        if ($open->isEmpty()) {
            return [];
        }

        $codes = $open->pluck('code')->unique()->values()->all();
        $names = Stock::whereIn('code', $codes)->pluck('name', 'code');
        // 終了日の終値。終了日にデータがなければ直近の終値（暫定 T7）。銘柄ごとに 1 回ずつ問い合わせないよう、まとめて読む
        $closes = [];
        foreach (array_chunk($codes, 500) as $chunk) {
            $latest = DB::table('daily_quotes')->whereIn('code', $chunk)->where('date', '<=', $run->end_date)->whereNotNull('adj_close')
                ->groupBy('code')->selectRaw('code, max(date) as last_date');
            $rows = DB::table('daily_quotes as q')->joinSub($latest, 'l', fn ($j) => $j->on('q.code', '=', 'l.code')->on('q.date', '=', 'l.last_date'))
                ->get(['q.code', 'q.adj_close']);
            foreach ($rows as $row) {
                $closes[$row->code] = $row->adj_close;
            }
        }

        return $open->map(function (BacktestTrade $t) use ($run, $names, $closes) {
            $close = Decimal::normalize($closes[$t->code] ?? null, 6);
            $price = Decimal::normalize($t->price, 6);

            return [
                'code' => $t->code,
                'name' => $names[$t->code] ?? '',
                'buy_date' => $t->execution_date,
                'quantity' => $t->quantity,
                'buy_price' => $price,
                'last_close' => $close,
                'unrealized' => $close === null ? null : bcmul(bcsub($close, $price, 6), (string) $t->quantity, 6),
                'stock_url' => route('backtests.stock', [$run, $t->code]),
            ];
        })->values()->all();
    }

    /** @return array<string, mixed> */
    public function stock(BacktestRun $run, string $code): array
    {
        $condition = BacktestCondition::fromSnapshot($run->condition_snapshot);

        // 開始日より前の遡り期間も薄く表示する（MA の見え方を確かめるため）
        $from = FetchDate::where('status', '!=', FetchDate::STATUS_HOLIDAY)->where('date', '<', $run->start_date)
            ->orderByDesc('date')->limit($condition->lookbackDays())->pluck('date')->last() ?? $run->start_date;

        $quotes = DB::table('daily_quotes')->where('code', $code)->whereBetween('date', [$from, $run->end_date])
            ->whereNotNull('adj_close')->orderBy('date')
            ->get(['date', 'adj_open', 'adj_high', 'adj_low', 'adj_close', 'adj_volume']);

        $candles = $volumes = [];
        $closes = [];
        $maLines = array_fill_keys(array_column($condition->buyMas, 'period'), []);
        foreach ($quotes as $q) {
            $lookback = $q->date < $run->start_date;
            $close = (float) $q->adj_close;
            $candles[] = [
                'time' => $q->date,
                'open' => (float) ($q->adj_open ?? $close),
                'high' => (float) ($q->adj_high ?? $close),
                'low' => (float) ($q->adj_low ?? $close),
                'close' => $close,
                'lookback' => $lookback,
            ];
            $volumes[] = ['time' => $q->date, 'value' => (float) $q->adj_volume, 'lookback' => $lookback];

            // 表示用の MA（エンジンと同じく、その銘柄の直近 N 本の終値の平均）
            $closes[] = $close;
            foreach (array_keys($maLines) as $n) {
                if (count($closes) >= $n) {
                    $maLines[$n][] = ['time' => $q->date, 'value' => round(array_sum(array_slice($closes, -$n)) / $n, 4)];
                }
            }
        }

        $trades = $run->trades()->where('code', $code)->orderBy('execution_date')->orderBy('id')->get();
        $numbers = new TradeNumbers($run->id);
        // 約定日の「日ごとの様子」：前の営業日の判断（順位・点数）と、その日の約定を見られる（docs/04 §10・§16）
        $dayUrl = fn (string $date) => route('backtests.show', [$run, 'day' => $date]).'#day';
        $markers = $trades->whereIn('side', ['buy', 'sell', 'delist'])->map(fn (BacktestTrade $t) => [
            'time' => $t->execution_date,
            'no' => $numbers->of($t),
            'day_url' => $dayUrl($t->execution_date),
            'side' => $t->side,
            'label' => $t->sideLabel(),
            'price' => Format::price($t->price),
            'quantity' => number_format($t->quantity),
            'decision_date' => Format::date($t->decision_date),
            'reason' => $this->reasons->format($t->side, $t->reason),
        ])->values()->all();

        // 買い・売りの組と取引損益
        $sells = $trades->whereIn('side', ['sell', 'delist'])->keyBy('buy_trade_id');
        $pairs = $trades->where('side', 'buy')->map(fn (BacktestTrade $buy) => [
            'no' => $numbers->of($buy),
            'buy' => $buy,
            'sell' => $sells[$buy->id] ?? null,
            // 買ったときの順位・点数（買いの理由に残っている）
            'buy_rank' => $buy->reason['rank'] ?? null,
            'buy_score' => $buy->reason['score'] ?? null,
            'buy_day_url' => $dayUrl($buy->execution_date),
            'sell_day_url' => isset($sells[$buy->id]) ? $dayUrl($sells[$buy->id]->execution_date) : null,
        ])->values()->all();

        return [
            'code' => $code,
            'stock' => Stock::find($code),
            'chartData' => [
                'candles' => $candles,
                'volumes' => $volumes,
                'maLines' => $maLines,
                'markers' => $markers,
                'startDate' => $run->start_date,
            ],
            'pairs' => $pairs,
            'skipped' => $trades->whereIn('side', ['sell_skipped', 'buy_skipped'])->values()->all(),
        ];
    }
}

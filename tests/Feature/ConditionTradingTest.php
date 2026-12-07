<?php

namespace Tests\Feature;

use App\Domain\Backtest\BacktestCondition;
use App\Domain\Backtest\BacktestEngine;
use App\Models\DailyRun;
use App\Models\FetchDate;
use App\Models\Notification;
use App\Models\PlannedOrder;
use App\Models\Portfolio;
use App\Models\PortfolioPosition;
use App\Models\SimulationCondition;
use App\Models\Stock;
use App\Services\Backtest\BacktestTarget;
use App\Services\Backtest\DatabasePriceSource;
use App\Services\Broker\FakeBrokerClient;
use App\Services\Trading\ConditionDecision;
use App\Services\Trading\MonthlyReport;
use App\Services\Trading\PaperFill;
use App\Services\Trading\PortfolioWatch;
use App\Services\Trading\TradingCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 売買ルールで自動運用する（2026-11-24、docs/06 §9）。
 * 本番の夕方の判定（ConditionDecision ＋ PaperFill）が、同じ売買ルールのバックテストとずれないこと
 */
class ConditionTradingTest extends TestCase
{
    use RefreshDatabase;

    private const CODES = ['10010', '10020', '10030', '10040', '10050', '10060'];

    /** @var list<string> */
    private array $days = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::CODES as $code) {
            Stock::create(['code' => $code, 'name' => "銘柄{$code}", 'market_code' => '0111', 'is_common_stock' => true]);
        }
        // 2026-01-05〜03-06 の平日。売買代金の並びが日によって入れ替わるよう、決まった式で値を作る
        for ($d = CarbonImmutable::parse('2026-01-05'); $d->lte(CarbonImmutable::parse('2026-03-06')); $d = $d->addDay()) {
            if ($d->isWeekend()) {
                continue;
            }
            $date = $d->toDateString();
            $n = count($this->days);
            $this->days[] = $date;
            FetchDate::create(['date' => $date, 'status' => FetchDate::STATUS_DONE]);
            foreach (self::CODES as $i => $code) {
                $close = 1000 + 37 * $i + 13 * (($n * ($i + 3)) % 11);
                $open = $close - 5 + $i;
                DB::table('daily_quotes')->insert(['code' => $code, 'date' => $date, 'open' => $open, 'close' => $close, 'adj_open' => $open, 'adj_high' => $close + 10,
                    'adj_low' => $open - 10, 'adj_close' => $close, 'adj_volume' => 1000, 'turnover_value' => 1e8 * (1 + (($n * ($i + 2) + $i * $i) * 5) % 17)]);
                DB::table('daily_metrics')->insert(['code' => $code, 'date' => $date, 'close' => $close, 'market_code' => '0111']);
            }
        }
    }

    private function rule(string $frequency = BacktestCondition::DECISION_MONTH_END, int $keep = 3, bool $fill = false): SimulationCondition
    {
        return SimulationCondition::factory()->create([
            'name' => 'テストの売買ルール', 'capital' => 2_000_000, 'target_holdings' => 2, 'buy_timing' => 'open', 'sell_timing' => 'open',
            'buy_mas' => [], 'buy_relations' => [], 'score_source' => 'turnover', 'score_period' => null, 'score_order' => 'desc',
            'decision_frequency' => $frequency, 'price_filter' => 'before_raw', 'price_max' => 5000, 'price_min' => 100,
            'sell_rank_enabled' => true, 'sell_rank_n' => $keep, 'fill_cash' => $fill,
        ]);
    }

    private function portfolio(SimulationCondition $rule, string $kind = Portfolio::KIND_REPLAY): Portfolio
    {
        $p = new Portfolio(['name' => "運用 {$kind}", 'kind' => $kind, 'target' => BacktestTarget::markets(['0111'])]);
        $p->useCondition($rule);
        $p->save();

        return $p;
    }

    /** 毎日「寄付で約定 → 夕方に判定」を回す（trading:replay と同じ） */
    private function runDays(Portfolio $p, string $from, string $to): void
    {
        foreach ($this->days as $d) {
            if ($d >= $from && $d <= $to) {
                (new PaperFill)->fill($p, $d);
                (new ConditionDecision)->run($p->refresh(), $d);
            }
        }
    }

    #[DataProvider('frequencies')]
    public function test_本番の判定は同じ売買ルールのバックテストと日ごとの評価額と売買が一致する(string $frequency, bool $fill = false): void
    {
        $rule = $this->rule($frequency, fill: $fill);
        $p = $this->portfolio($rule);
        $from = '2026-01-30';
        $to = '2026-03-06';
        $this->runDays($p, $from, $to);

        $condition = BacktestCondition::fromSnapshot($rule->toSnapshot());
        $result = (new BacktestEngine)->run($condition, new DatabasePriceSource(self::CODES, ['0111']), $this->days, $from, $to, self::CODES, [], end($this->days));
        $ledger = $p->daily()->orderBy('date')->pluck('value', 'date')->map(fn ($v) => (float) $v)->all();
        foreach ($result->daily as $d) {
            $this->assertEqualsWithDelta(2_000_000 + (float) $d['cumulative_pnl'], $ledger[$d['date']], 1.0, "{$d['date']} の評価額");
        }
        $buys = array_values(array_filter($result->trades, fn ($t) => $t['side'] === 'buy'));
        $this->assertNotEmpty($buys);
        $this->assertSame(
            array_map(fn ($t) => [$t['code'], $t['execution_date'], $t['quantity']], $buys),
            $p->positions()->orderBy('buy_date')->orderBy('id')->get()->map(fn ($x) => [$x->code, $x->buy_date, $x->shares])->all(),
        );
        // 余ったお金で株数を足す条件（2026-11-27）：株数を足した買いの注文がある（株数は上でバックテストと一致を確かめた）
        $this->assertSame($fill, $p->plannedOrders()->where('side', 'buy')->get()->contains(fn ($o) => ($o->reason_detail['filled'] ?? 0) > 0));
        // CSV の「予定」の最後の列に足した株数が出る
        $planned = array_slice((new MonthlyReport)->tables($p, '2026-01-30')['予定'], 1);
        $this->assertSame($fill, collect($planned)->contains(fn ($row) => end($row) !== '' && end($row) > 0));
        // 判断の日だけ判断の中身を残す（月末だけなら 1/30・2/27、週末だけなら金曜。最後の日 3/6 も、本番は次の営業日を見当で決めて判断する）
        $expected = $frequency === BacktestCondition::DECISION_MONTH_END ? ['2026-01-30', '2026-02-27'] : array_values(array_filter($this->days, fn ($d) => $d >= $from && CarbonImmutable::parse($d)->isFriday()));
        $this->assertSame($expected, $p->decisions()->orderBy('date')->pluck('date')->all());
    }

    public static function frequencies(): array
    {
        return ['月末だけ' => [BacktestCondition::DECISION_MONTH_END], '週末だけ' => [BacktestCondition::DECISION_WEEK_END],
            '月末だけ・余ったお金で株数を足す' => [BacktestCondition::DECISION_MONTH_END, true], '週末だけ・余ったお金で株数を足す' => [BacktestCondition::DECISION_WEEK_END, true]];
    }

    public function test_今日が月末かは先の取引カレンダーで決める(): void
    {
        // 日足がない先の日：取引カレンダー（3/9 月曜が営業日）。3/6 は月末でない
        DB::table('market_calendar')->insert([['date' => '2026-03-07', 'is_business_day' => false], ['date' => '2026-03-08', 'is_business_day' => false], ['date' => '2026-03-09', 'is_business_day' => true]]);
        $this->assertSame('2026-03-09', TradingCalendar::nextBusinessDay('2026-03-06'));
        $this->assertSame('2026-01-06', TradingCalendar::nextBusinessDay('2026-01-05')); // 過去の日は日足のある日
    }

    public function test_売れなかった売りは次の営業日にもう一度出し_保有数を超えたらお知らせ_停止中は買わない(): void
    {
        $p = $this->portfolio($this->rule(keep: 2), Portfolio::KIND_TRIAL);
        $this->runDays($p, '2026-01-30', '2026-02-27');
        $sells = PlannedOrder::where('decision_date', '2026-02-27')->where('side', 'sell')->get();
        $this->assertNotEmpty($sells, '2/27 の入れ替えで売りが出る');
        $buys = PlannedOrder::where('decision_date', '2026-02-27')->where('side', 'buy')->get();

        // 3/2 の寄付：売りは寄らず（約定せず）、買いは約定した。持ち株が保有数を超える
        $sells->each->update(['status' => PlannedOrder::STATUS_NOT_FILLED]);
        foreach ($buys as $o) {
            PortfolioPosition::create(['portfolio_id' => $p->id, 'code' => $o->code, 'shares' => $o->shares, 'buy_price' => 1000, 'buy_date' => '2026-03-02', 'peak' => 1000, 'last_price' => 1000]);
            $o->update(['status' => PlannedOrder::STATUS_FILLED, 'filled_on' => '2026-03-02', 'filled_shares' => $o->shares, 'filled_price' => 1000]);
        }
        $p->forceFill(['status' => Portfolio::STATUS_STOPPED, 'stop_reason' => Portfolio::STOP_MANUAL])->save();
        $out = (new ConditionDecision)->run($p->refresh(), '2026-03-02');
        (new PortfolioWatch)->afterConditionDecision($p->refresh(), '2026-03-02');

        // 判断の日でない 3/2 も、売れなかった売りを出し直す（停止中でも売りは出す）
        $this->assertSame(['decision_day' => false, 'sells' => 0, 'buys' => 0, 'retries' => $sells->count()], array_intersect_key($out, array_flip(['decision_day', 'sells', 'buys', 'retries'])));
        $this->assertSame($sells->pluck('code')->sort()->values()->all(), PlannedOrder::where('decision_date', '2026-03-02')->where('reason', 'retry')->pluck('code')->sort()->values()->all());
        $this->assertSame(1, Notification::where('kind', 'over_holdings')->count());
        $this->assertStringStartsWith('【テスト】', Notification::where('kind', 'over_holdings')->value('title'));
    }

    public function test_月末に月ごとの成績と見直しの合図を作りCSVを書き出す(): void
    {
        $p = $this->portfolio($this->rule(), Portfolio::KIND_TRIAL);
        $p->forceFill(['csv_auto' => true])->save();
        $this->runDays($p, '2026-01-30', '2026-02-27');
        $dir = storage_path('framework/testing/reports');
        config(['trading.report_dir' => $dir]);
        (new MonthlyReport)->afterEvening(collect([$p->refresh()]), '2026-02-27');

        $month = $p->months()->first();
        $this->assertSame(['2026-01-30', '2026-02-27'], [$month->from_date, $month->to_date]);
        $this->assertNotNull($month->market_pct);
        $files = glob("{$dir}/運用{$p->id}_2026-02-27_*.csv");
        $this->assertCount(4, $files);
        $judged = file_get_contents("{$dir}/運用{$p->id}_2026-02-27_判断.csv");
        $this->assertStringContainsString('1001', $judged); // 並びの銘柄（4 桁）
        $this->assertSame(1, Notification::where('kind', 'csv')->count());
        array_map('unlink', $files);

        // 画面からも書き出せる（zip）
        $this->get(route('trading.portfolios.report', ['portfolio' => $p, 'date' => '2026-02-27']))->assertOk()->assertDownload("portfolio{$p->id}_2026-02-27.zip");
        // 判断の日でない日も選べる（直前の判断の中身と、その日までの予定・約定）
        $this->get(route('trading.portfolios.report', ['portfolio' => $p, 'date' => '2026-02-18']))->assertOk()->assertDownload("portfolio{$p->id}_2026-02-18.zip");
        $tables = (new MonthlyReport)->tables($p, '2026-02-18');
        $this->assertSame('2026-01-30', $tables['判断'][1][0]);
        $this->get(route('trading.portfolios.report', ['portfolio' => $p, 'date' => '2026-01-20']))->assertSessionHas('error'); // まだ判断がない
    }

    public function test_見直しの合図の決まり(): void
    {
        $below = ['return' => 1.0, 'market' => 2.0];
        $above = ['return' => 3.0, 'market' => 2.0];
        $this->assertSame(['streak'], MonthlyReport::signals([...array_fill(0, 5, $above), ...array_fill(0, 6, $below)]));
        $this->assertSame([], MonthlyReport::signals([$above, ...array_fill(0, 5, $below)]));
        // 12 か月の合計：+3 × 4 − 1 × 8（自分 4）＜ 2 × 12（市場 24）
        $this->assertSame(['streak', 'sum'], MonthlyReport::signals([...array_fill(0, 4, $above), ...array_fill(0, 8, $below)]));
        $this->assertSame(['loss'], MonthlyReport::signals([['return' => -15.0, 'market' => 1.0]])); // −15%
    }

    public function test_夕方の流れ_試運転は作り物で約定し判定して送る(): void
    {
        $fake = new FakeBrokerClient(FakeBrokerClient::ACCOUNT_TRIAL);
        $fake->reset();
        $p = $this->portfolio($this->rule(), Portfolio::KIND_TRIAL);
        foreach (['18:00', '18:05', '18:10'] as $t) {
            $this->artisan('trading:daily', ['kind' => 'evening', '--at' => "2026-02-27 {$t}"])->assertSuccessful();
        }
        $this->assertSame('completed', DailyRun::where('kind', 'evening')->value('status'));
        // 月末の判断：2 銘柄を買う予定を、作り物の証券会社（試運転の口座）に送った
        $this->assertSame(['sent', 'sent'], PlannedOrder::where('decision_date', '2026-02-27')->pluck('status')->all());
        $this->assertCount(2, $fake->state()['orders']);

        // 次の営業日の夕方：作り物が 3/2 の始値で約定させ、取り込んで帳簿に入れてから判定する（3/2 は判断の日でない）
        foreach (['18:00', '18:05', '18:10'] as $t) {
            $this->artisan('trading:daily', ['kind' => 'evening', '--at' => "2026-03-02 {$t}"])->assertSuccessful();
        }
        $this->assertSame(2, $p->openPositions()->count());
        $this->assertSame(['filled', 'filled'], PlannedOrder::where('decision_date', '2026-02-27')->pluck('status')->all());
        $this->assertTrue((bool) DB::table('broker_snapshots')->where('scope', 'trial')->orderByDesc('id')->value('matched'));
        $this->assertSame('2026-03-02', $p->fresh()->last_decision_on);
    }

    public function test_前の晩に弾かれた売りは朝に1回だけ送り直す(): void
    {
        $p = $this->portfolio($this->rule(keep: 2), Portfolio::KIND_TRIAL);
        $this->runDays($p, '2026-01-30', '2026-02-27');
        $sell = PlannedOrder::where('decision_date', '2026-02-27')->where('side', 'sell')->first();
        $sell->update(['status' => PlannedOrder::STATUS_ERROR, 'error_message' => '弾かれた']);
        $this->assertSame(1, ConditionDecision::requeueRejectedSells($p->refresh()));
        $this->assertSame([PlannedOrder::STATUS_PLANNED, true], [$sell->fresh()->status, $sell->fresh()->reason_detail['morning_retry']]);
        // 朝も弾かれたら、もう送り直さない（その日の夕方に出し直す）
        $sell->update(['status' => PlannedOrder::STATUS_ERROR]);
        $this->assertSame(0, ConditionDecision::requeueRejectedSells($p->refresh()));
    }

    public function test_相場の合図のお知らせ_レベル1の下げとレベル2の200日線(): void
    {
        // 2026-02-27 まで 250 営業日：210 日は 2000、そのあと 2/27 までの 40 日は、最初の 10 日が 2000・残り 30 日が 1950
        // （2/26 は 40 日中 29 日・2/27 は 30 日が 200 日線より下）。2/27 は 1850（前日比 −5.13%）にもする
        $days = [];
        for ($d = CarbonImmutable::parse('2026-02-27'); count($days) < 250; $d = $d->subDay()) {
            if (! $d->isWeekend()) {
                $days[] = $d->toDateString();
            }
        }
        foreach (array_reverse($days) as $i => $date) {
            DB::table('topix_daily')->insert(['date' => $date, 'close' => match (true) { $i === 249 => 1850, $i >= 220 => 1950, default => 2000 }]);
        }
        $alert = new \App\Services\Trading\MarketAlert;
        $alert->check('2026-02-26');
        $this->assertSame([], Notification::pluck('title')->all()); // 2/26 はまだ 40 日中 29 日
        $alert->check('2026-02-27');
        $alert->check('2026-02-27'); // 同じ日は 2 回出さない
        $this->assertSame(['【レベル1】TOPIX が前日比 -5.13%（02/27）', '【レベル2】見直しの合図：TOPIX が直近 40 営業日のうち 30 日、200 日線より下'],
            Notification::orderBy('id')->pluck('title')->all());
    }

    public function test_月ごとに外した銘柄と外さなかった銘柄の平均騰落率を残す(): void
    {
        $p = $this->portfolio($this->rule(), Portfolio::KIND_TRIAL);
        $this->runDays($p, '2026-01-30', '2026-02-27');
        $decision = $p->decisions()->where('date', '2026-01-30')->first();
        // 外す物差しを使わない売買ルールなので、外した銘柄はなし・外さなかった銘柄は 6 つ
        $this->assertCount(6, $decision->kept_codes);
        $m = (new MonthlyReport)->closeMonth($p->refresh(), '2026-02-27');
        $this->assertSame([null, 0, 6], [$m->cut_pct, $m->cut_count, $m->kept_count]);
        $this->assertEqualsWithDelta($m->market_pct, $m->kept_pct, 1e-3); // 外さなければ、外さなかった銘柄の平均は市場平均と同じ
        $this->assertSame(['外した銘柄の平均騰落率(%)', '外した銘柄の数', '外さなかった銘柄の平均騰落率(%)', '外さなかった銘柄の数'],
            array_slice((new MonthlyReport)->tables($p, '2026-02-27')['月ごと'][0], -4));
    }
}

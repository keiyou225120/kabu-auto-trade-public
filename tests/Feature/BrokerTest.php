<?php

namespace Tests\Feature;

use App\Models\FetchDate;
use App\Models\PlannedOrder;
use App\Models\Portfolio;
use App\Models\PortfolioPosition;
use App\Services\Broker\BrokerOrderRejected;
use App\Services\Broker\BrokerUnavailable;
use App\Services\Broker\FakeBrokerClient;
use App\Services\Broker\KabuStationClient;
use App\Services\Trading\OrderImporter;
use App\Services\Trading\OrderSender;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http as HttpFacade;
use Tests\TestCase;

/**
 * V2 フェーズ 2：証券会社とのやり取り（送信・取り込み・突き合わせ。docs/06 §6）
 */
class BrokerTest extends TestCase
{
    use RefreshDatabase;

    private Portfolio $portfolio;

    private FakeBrokerClient $broker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->portfolio = $this->makePortfolio(['last_decision_on' => '2026-01-07']);
        $this->broker = new FakeBrokerClient;
        $this->broker->reset();
    }

    private function plan(string $side, string $code, int $shares, ?int $rank = null, string $date = '2026-01-07', ?int $positionId = null): PlannedOrder
    {
        return PlannedOrder::create(['portfolio_id' => $this->portfolio->id, 'decision_date' => $date, 'side' => $side, 'code' => $code, 'shares' => $shares,
            'reason' => $side === 'buy' ? 'rank' : 'trailing', 'rank' => $rank, 'position_id' => $positionId]);
    }

    private function position(string $code, int $shares, float $price): PortfolioPosition
    {
        return PortfolioPosition::create(['portfolio_id' => $this->portfolio->id, 'code' => $code, 'shares' => $shares, 'buy_price' => $price, 'buy_date' => '2026-01-05', 'peak' => $price, 'last_price' => $price]);
    }

    public function test_送ってよい時間は判定の日の引け後から次の営業日の8時50分まで(): void
    {
        $at = fn (string $t) => OrderSender::window('2026-01-09', CarbonImmutable::parse($t)); // 金曜の判定
        $this->assertSame('early', $at('2026-01-09 15:00'));
        $this->assertSame('ok', $at('2026-01-09 18:00'));
        $this->assertSame('ok', $at('2026-01-10 10:00'));   // 土曜
        $this->assertSame('ok', $at('2026-01-12 08:49'));   // 月曜の朝
        $this->assertSame('late', $at('2026-01-12 08:50'));
        $this->assertSame('late', $at('2026-01-13 08:00')); // 月曜の寄付を過ぎた
        FetchDate::create(['date' => '2026-01-12', 'status' => FetchDate::STATUS_HOLIDAY]); // 月曜が祝日なら火曜の朝まで
        $this->assertSame('ok', $at('2026-01-13 08:00'));
    }

    public function test_売りが先で買いは順位の順に送り弾かれたらエラー前の判定の予定は見送り(): void
    {
        $p = $this->position('10010', 100, 1000);
        $this->broker->configure(['positions' => ['1001' => 100], 'rejects' => ['2002' => 11]]);
        $old = $this->plan('buy', '40040', 100, 1, '2026-01-06');
        $this->plan('buy', '30030', 100, 2);
        $this->plan('buy', '20020', 100, 1);
        $this->plan('sell', '10010', 100, positionId: $p->id);

        $result = (new OrderSender($this->broker, 0))->send($this->portfolio, CarbonImmutable::parse('2026-01-07 18:00'));
        $this->assertSame(['sent' => 2, 'rejected' => 1, 'skipped' => 1, 'waiting' => 0, 'message' => null], $result);
        $this->assertSame('skipped', $old->fresh()->status);
        $this->assertSame(['1001', '3003'], array_column(array_values($this->broker->state()['orders']), 'symbol')); // 売りが先、弾かれた 2002 は残らない
        $this->assertSame(['10010' => 'sent', '20020' => 'error', '30030' => 'sent'], PlannedOrder::where('decision_date', '2026-01-07')->orderBy('code')->pluck('status', 'code')->all());
        $this->assertStringContainsString('コード 11', PlannedOrder::where('code', '20020')->value('error_message'));
        // 買いの前後の余力を残す（作り物は 1 件 30 万円押さえる）
        $o = PlannedOrder::where('code', '30030')->first();
        $this->assertSame(300_000.0, (float) $o->cash_before - (float) $o->cash_after);
    }

    public function test_ログインしていなければ予定のまま締め切りを過ぎたら見送り(): void
    {
        $this->plan('buy', '20020', 100, 1);
        $this->broker->configure(['available' => false]);
        $sender = new OrderSender($this->broker, 0);
        $this->assertSame(1, $sender->send($this->portfolio, CarbonImmutable::parse('2026-01-07 18:00'))['waiting']);
        $this->assertSame('planned', PlannedOrder::value('status'));
        $this->assertSame(1, $sender->send($this->portfolio, CarbonImmutable::parse('2026-01-08 08:55'))['skipped']);
        $this->assertSame('skipped', PlannedOrder::value('status'));
    }

    public function test_取り込みで約定値を帳簿に記録し一部約定と寄らずも扱う(): void
    {
        $p = $this->position('10010', 300, 1000);
        $this->broker->configure(['positions' => ['1001' => 300], 'partial' => ['1001' => 100, '3003' => 200]]);
        $this->plan('sell', '10010', 300, positionId: $p->id);
        $this->plan('buy', '20020', 100, 1);
        $this->plan('buy', '30030', 300, 2);
        (new OrderSender($this->broker, 0))->send($this->portfolio, CarbonImmutable::parse('2026-01-07 18:00'));
        DB::table('daily_quotes')->insert([
            ['code' => '10010', 'date' => '2026-01-08', 'adj_open' => 1100, 'adj_close' => 1100],
            ['code' => '30030', 'date' => '2026-01-08', 'adj_open' => 500, 'adj_close' => 500],
        ]); // 20020 は寄らず
        $this->broker->settle('2026-01-08');

        $importer = new OrderImporter($this->broker);
        $this->assertSame(['filled' => 0, 'partial' => 2, 'not_filled' => 1, 'waiting' => 0], $importer->importOrders($this->portfolio, '2026-01-08'));
        // 売り 300 株のうち 100 株だけ約定：100 株は売った記録、200 株は持ち続ける
        $this->assertSame([['closed', 100, 1100.0, 10_000.0], ['open', 200, null, null]],
            PortfolioPosition::where('code', '10010')->orderBy('status')->get()->map(fn ($x) => [$x->status, $x->shares, $x->sell_price, $x->pnl])->all());
        // 買い 300 株のうち 200 株：約定した分だけ持つ。最高値は約定値から
        $bought = PortfolioPosition::where('code', '30030')->first();
        $this->assertSame([200, 500.0, 500.0, '2026-01-08'], [$bought->shares, $bought->buy_price, $bought->peak, $bought->buy_date]);
        $this->assertSame('not_filled', PlannedOrder::where('code', '20020')->value('status'));
        $this->assertSame('2026-01-08', $this->portfolio->fresh()->last_fill_on);

        // 突き合わせ：作り物の証券会社の持ち株と帳簿は合っている。時価は最後の終値 × 株数（10010 は 200 株 × 1,100、30030 は 200 株 × 500）
        $snapshot = $importer->reconcile('2026-01-08');
        $this->assertTrue($snapshot->matched);
        $this->assertSame(320_000.0, $snapshot->holdings_value);
    }

    public function test_突き合わせで株式分割と手で売ったものを帳簿に記録する(): void
    {
        $this->position('10010', 100, 1000);
        $this->position('20020', 100, 500);
        $this->broker->configure(['positions' => ['1001' => 200, '9999' => 100]]); // 1001 は 1:2 分割、2002 は手で売った、9999 は手で買った
        $snapshot = (new OrderImporter($this->broker))->reconcile('2026-01-08');

        $this->assertFalse($snapshot->matched);
        $this->assertSame(['split', 'manual_sold', 'not_in_ledger'], array_column($snapshot->reconciliation['diffs'], 'kind'));
        $split = PortfolioPosition::where('code', '10010')->first();
        $this->assertSame([200, 500.0, 500.0], [$split->shares, $split->buy_price, $split->peak]);
        $this->assertSame(['closed', 'manual'], [PortfolioPosition::where('code', '20020')->value('status'), PortfolioPosition::where('code', '20020')->value('sell_reason')]);
    }

    public function test_本物のクライアントは公式の項目で送りパスワードとトークンを外に出さない(): void
    {
        HttpFacade::fake([
            '*/token' => HttpFacade::response(['ResultCode' => 0, 'Token' => 'tok-123']),
            '*/sendorder' => HttpFacade::sequence()
                ->push(['Result' => 0, 'OrderId' => '20260108A01N0001'])
                ->push(['Result' => 21, 'OrderId' => null]),
            '*/orders*' => HttpFacade::response([['ID' => '20260108A01N0001', 'State' => 5, 'OrderQty' => 300, 'CumQty' => 300, 'Details' => [
                ['RecType' => 1, 'Price' => 0, 'Qty' => 300], ['RecType' => 8, 'Price' => 1000, 'Qty' => 100], ['RecType' => 8, 'Price' => 1003, 'Qty' => 200],
            ]]]),
            '*/positions*' => HttpFacade::response([['Symbol' => '7203', 'AccountType' => 4, 'Side' => '2', 'LeavesQty' => 300, 'Valuation' => 900_000], ['Symbol' => '7203', 'AccountType' => 2, 'Side' => '2', 'LeavesQty' => 100, 'Valuation' => 300_000]]),
            '*/wallet/cash' => HttpFacade::response(['StockAccountWallet' => 5_700_000]),
        ]);
        $client = new KabuStationClient(app(Http::class), 'http://localhost:18081/kabusapi', 'secret-pass', config('services.kabu'));

        $this->assertSame('20260108A01N0001', $client->sendOrder('72030', 'buy', 300));
        HttpFacade::assertSent(fn (Request $r) => str_ends_with($r->url(), '/sendorder') && $r->header('X-API-KEY') === ['tok-123'] && $r->data() === [
            'Symbol' => '7203', 'Exchange' => 9, 'SecurityType' => 1, 'Side' => '2', 'CashMargin' => 1, 'DelivType' => 2, 'FundType' => '02',
            'AccountType' => 4, 'Qty' => 300, 'FrontOrderType' => 13, 'Price' => 0, 'ExpireDay' => 0,
        ]);
        try {
            $client->sendOrder('72030', 'buy', 300);
            $this->fail('余力不足は弾かれるはず');
        } catch (BrokerOrderRejected $e) {
            $this->assertTrue($e->isInsufficientFunds());
            $this->assertStringNotContainsString('secret-pass', $e->getMessage());
            $this->assertStringNotContainsString('tok-123', $e->getMessage());
        }
        $order = $client->order('20260108A01N0001');
        $this->assertSame([true, 300, 1002.0], [$order->finished, $order->filledQty, $order->averagePrice()]);
        $this->assertSame(['7203' => 300], $client->positions()); // 特定口座の買いだけ
        $this->assertSame(5_700_000.0, $client->cash());
        $this->assertSame(1_200_000.0, $client->holdingsValue()); // 時価は口座全体（一般口座の分も入れる）
    }

    public function test_本物のクライアントはトークンが取れなければ使えない(): void
    {
        HttpFacade::fake(['*/token' => HttpFacade::response(['Code' => 4001017, 'Message' => '未ログイン'], 500)]);
        $client = new KabuStationClient(app(Http::class), 'http://localhost:18081/kabusapi', 'secret-pass', config('services.kabu'));
        $this->assertFalse($client->isAvailable());
        $this->expectException(BrokerUnavailable::class);
        $client->cash();
    }
}

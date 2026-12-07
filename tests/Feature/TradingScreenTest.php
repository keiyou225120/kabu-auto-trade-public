<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\BrokerSnapshot;
use App\Models\Notification;
use App\Models\PlannedOrder;
use App\Models\Portfolio;
use App\Models\PortfolioDaily;
use App\Models\PortfolioPosition;
use App\Models\SimulationCondition;
use App\Services\Broker\BrokerClient;
use App\Services\Trading\PortfolioWatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

/**
 * V2 フェーズ 3：見張り（お知らせ）と自動運用の画面（docs/06 §7）
 */
class TradingScreenTest extends TestCase
{
    use RefreshDatabase;

    private Portfolio $portfolio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Cache::forget('fake-broker-state');
        $this->portfolio = $this->makePortfolio(['last_decision_on' => '2026-02-03'], ['name' => '売買代金の上位／MA25 乖離が小さい順', 'sell_trailing_enabled' => true, 'sell_trailing_pct' => '10']);
    }

    private function daily(string $date, float $value, bool $switched = false, ?string $rule = 'ルール', float $drawdown = 0): void
    {
        PortfolioDaily::create(['portfolio_id' => $this->portfolio->id, 'date' => $date, 'value' => $value, 'realized' => 0, 'unrealized' => $value - 3_000_000,
            'peak' => max($value, 3_000_000), 'drawdown' => $drawdown, 'positions' => 1, 'rule_name' => $rule, 'switched' => $switched]);
    }

    public function test_ダッシュボードに運用の様子と持ち株と注文予定を出す(): void
    {
        $this->daily('2026-02-02', 3_000_000, true);
        $this->daily('2026-02-03', 3_150_000);
        PortfolioPosition::create(['portfolio_id' => $this->portfolio->id, 'code' => '72030', 'shares' => 100, 'buy_price' => 2500, 'buy_date' => '2026-02-03', 'peak' => 2800, 'last_price' => 2600]);
        PlannedOrder::create(['portfolio_id' => $this->portfolio->id, 'decision_date' => '2026-02-03', 'side' => 'buy', 'code' => '67580', 'shares' => 100, 'reason' => 'rank', 'rank' => 1]);
        BrokerSnapshot::create(['date' => '2026-02-04', 'taken_at' => now(), 'positions' => ['7203' => 100], 'cash' => 5_000_000, 'holdings_value' => 1_000_000, 'matched' => true, 'reconciliation' => ['diffs' => [], 'fixes' => []]]);
        $trial = $this->makePortfolio(['name' => '試し', 'kind' => Portfolio::KIND_TRIAL]);

        // kabuステーションの API パスワードが未設定のときは「未設定」とだけ出し、口座の目安・突き合わせは出さない
        $this->get('/')->assertOk()->assertSee('未設定です')->assertDontSee('口座の目安');

        // 本物の証券会社にログイン中（ここでは作り物でない相手の代わり）
        $real = Mockery::mock(BrokerClient::class);
        $real->shouldReceive('isAvailable')->andReturn(true);
        $this->app->instance(BrokerClient::class, $real);

        // 一覧：運用を 1 行ずつ
        $this->get('/')->assertOk()
            ->assertSee('ログイン中')
            ->assertSee('売買代金の上位／MA25 乖離が小さい順')
            ->assertSee('3,150,000 円')->assertSee('+5.00%')->assertSee('1 / 10')->assertSee('0 売・1 買')
            ->assertSee(route('trading.show', $this->portfolio), false)
            ->assertSee('API の利用条件')
            ->assertSee('6,000,000 円')->assertSee('2.00 倍')   // 口座の目安 ＝ 買付余力 500 万 ＋ 時価 100 万、運用額 300 万の 2 倍
            ->assertDontSee(route('trading.show', $trial), false);
        // 詳細：持ち株と注文予定
        $this->get(route('trading.show', $this->portfolio))->assertOk()
            ->assertSee('2,520')        // 売る線 ＝ 最高値 2,800 の −10%
            ->assertSee('1 位')->assertSee('予定');
        // テストデータのタブ：運用の一覧だけを切り替える（本物の証券会社の様子はどちらのタブにも出す）
        $this->get('/?test=1')->assertOk()->assertSee(route('trading.show', $trial), false)->assertSee('試運転')->assertDontSee('売買代金の上位／MA25 乖離が小さい順');
        $this->get(route('trading.ledger', $this->portfolio))->assertOk()->assertSee('売買の履歴')->assertSee('2026-02');
    }

    public function test_運用は売買ルールで作り_差し替えると最大DDの最高値を数え直し_種類は変えられない(): void
    {
        $rule = SimulationCondition::factory()->create(['name' => 'T4C', 'capital' => 3_000_000, 'target_holdings' => 10]);
        $other = SimulationCondition::factory()->create(['name' => 'T4C-600万', 'capital' => 6_000_000, 'target_holdings' => 20]);
        $this->get(route('trading.portfolios.create'))->assertOk()->assertSee('T4C-600万');
        $this->post(route('trading.portfolios.store'), ['name' => '試運転 1', 'kind' => 'replay', 'simulation_condition_id' => $rule->id, 'markets' => ['0111']])
            ->assertSessionHasErrors('kind');
        $this->post(route('trading.portfolios.store'), ['name' => '試運転 1', 'kind' => Portfolio::KIND_TRIAL, 'simulation_condition_id' => $rule->id, 'markets' => ['0111'], 'csv_auto' => '1'])
            ->assertRedirect();
        $p = Portfolio::where('name', '試運転 1')->first();
        // 運用額・保有数は売買ルールの値。使い始めたときの写しを持つ
        $this->assertSame([Portfolio::KIND_TRIAL, 3_000_000, 10, 'T4C', true], [$p->kind, $p->capital, $p->holdings, $p->condition_snapshot['name'], $p->csv_auto]);
        $rule->update(['name' => '直した T4C']);
        $this->assertSame('T4C', $p->fresh()->condition_snapshot['name']);
        $this->get(route('trading.show', $p))->assertOk()->assertSee('T4C')->assertSee('運用中')->assertSee('使っている売買ルールの中身');

        $p->forceFill(['dd_peak' => 3_500_000])->save();
        $this->put(route('trading.portfolios.update', $p), ['name' => '試運転 1', 'kind' => Portfolio::KIND_LIVE, 'simulation_condition_id' => $other->id, 'markets' => ['0111']])
            ->assertSessionHasErrors('kind');
        $this->put(route('trading.portfolios.update', $p), ['name' => '試運転 1', 'simulation_condition_id' => $other->id, 'markets' => ['0111']])->assertRedirect();
        $p = $p->fresh();
        $this->assertSame([6_000_000, 20, null, false], [$p->capital, $p->holdings, $p->dd_peak, $p->csv_auto]);
        $this->assertNotNull($p->dd_reset_on);
    }

    public function test_停止と開始_最大DDから開始すると最後の評価額を新しい最高値にする(): void
    {
        $this->daily('2026-02-03', 2_200_000, drawdown: -26.7);
        $this->portfolio->forceFill(['status' => Portfolio::STATUS_STOPPED, 'stop_reason' => Portfolio::STOP_DRAWDOWN, 'stopped_on' => '2026-02-03', 'dd_peak' => 3_000_000])->save();
        $this->get(route('trading.show', $this->portfolio))->assertOk()->assertSee('停止中（最大 DD）')->assertSee('開始');
        $this->get('/')->assertSee('停止中（最大 DD）');
        $this->post(route('trading.portfolios.toggle', $this->portfolio))->assertRedirect(route('trading.show', $this->portfolio));
        $p = $this->portfolio->fresh();
        $this->assertSame([Portfolio::STATUS_ACTIVE, null, 2_200_000.0], [$p->status, $p->stop_reason, $p->dd_peak]);

        // 手で止める → 開始（最高値はそのまま）
        $this->post(route('trading.portfolios.toggle', $p));
        $this->assertSame([Portfolio::STATUS_STOPPED, Portfolio::STOP_MANUAL], [$p->fresh()->status, $p->fresh()->stop_reason]);
        $this->post(route('trading.portfolios.toggle', $p));
        $this->assertSame([Portfolio::STATUS_ACTIVE, 2_200_000.0], [$p->fresh()->status, $p->fresh()->dd_peak]);
    }

    public function test_最大DDのお知らせは同じものを2回出さない(): void
    {
        $this->portfolio->forceFill(['status' => Portfolio::STATUS_STOPPED, 'stop_reason' => Portfolio::STOP_DRAWDOWN, 'stopped_on' => '2026-06-02'])->save();
        $watch = new PortfolioWatch;
        $watch->afterConditionDecision($this->portfolio->fresh(), '2026-06-02');
        $watch->afterConditionDecision($this->portfolio->fresh(), '2026-06-02');

        $this->assertSame(['dd_stop'], Notification::orderBy('id')->pluck('kind')->all());
        $this->get('/')->assertSee('お知らせ（未読 1）');
    }

    public function test_送信と突き合わせのお知らせ(): void
    {
        $o = PlannedOrder::create(['portfolio_id' => $this->portfolio->id, 'decision_date' => '2026-02-03', 'side' => 'buy', 'code' => '67580', 'shares' => 100,
            'reason' => 'rank', 'rank' => 1, 'status' => 'error', 'error_message' => '余力不足（可能額不正エラー）（コード 21）']);
        $watch = new PortfolioWatch;
        $watch->afterSend($this->portfolio, ['sent' => 0, 'rejected' => 1, 'skipped' => 0, 'waiting' => 2, 'message' => 'kabuステーションにログインしていないので、まだ送りません']);
        $this->assertSame(['order_error', 'not_sent'], Notification::orderBy('id')->pluck('kind')->all());
        $this->assertStringContainsString('口座のお金', Notification::where('kind', 'order_error')->value('body'));

        $snapshot = BrokerSnapshot::create(['date' => '2026-02-04', 'taken_at' => now(), 'positions' => [], 'cash' => 0, 'matched' => false,
            'reconciliation' => ['diffs' => [['symbol' => '4063', 'ledger' => 0, 'broker' => 100, 'kind' => 'not_in_ledger'], ['symbol' => '7203', 'ledger' => 100, 'broker' => 0, 'kind' => 'manual_sold']],
                'fixes' => ['7203：証券会社にないので、手で売ったものとして記録した（値段は最後の終値）']]]);
        $watch->afterReconcile($snapshot);
        $this->assertStringContainsString('4063：帳簿にない', Notification::where('kind', 'reconcile')->value('body'));
        $this->assertSame(1, Notification::where('kind', 'fixed')->count());

        $this->post(route('trading.notifications.read', Notification::first()))->assertRedirect();
        $this->post(route('trading.notifications.read-all'))->assertRedirect();
        $this->assertSame(0, Notification::unread()->count());
    }

    public function test_API_の利用条件は手で約定した日を記録すると数え直す(): void
    {
        $this->portfolio->forceFill(['last_fill_on' => '2026-01-10'])->save();
        $watch = new PortfolioWatch;
        $this->assertSame('warn', $watch->apiUsage('2026-03-12')['level']);
        $this->assertSame(1, Notification::where('kind', 'api_usage')->unread()->count());

        $this->post(route('trading.manual-fill'), ['date' => '2099-01-01'])->assertSessionHasErrors('date'); // 先の日は入れられない
        $this->post(route('trading.manual-fill'), ['date' => '2026-03-11'])->assertSessionHas('success');
        $this->assertSame('2026-03-11', AppSetting::read(AppSetting::MANUAL_FILL_ON));
        $this->assertSame(0, Notification::where('kind', 'api_usage')->unread()->count());
        $this->assertSame(['since' => '2026-03-11', 'days' => 1, 'level' => null], $watch->apiUsage('2026-03-12'));
    }

    public function test_停止中の運用だけ削除でき_本番は持ち株が残っていると削除できない(): void
    {
        $this->post(route('trading.portfolios.destroy', $this->portfolio), ['_method' => 'DELETE'])->assertSessionHas('error');
        $this->portfolio->stop(Portfolio::STOP_MANUAL, '2026-02-03');
        PortfolioPosition::create(['portfolio_id' => $this->portfolio->id, 'code' => '72030', 'shares' => 100, 'buy_price' => 2500, 'buy_date' => '2026-02-03', 'peak' => 2800, 'last_price' => 2600]);
        $this->delete(route('trading.portfolios.destroy', $this->portfolio))->assertSessionHas('error');
        $this->assertNotNull($this->portfolio->fresh());

        PortfolioPosition::query()->update(['status' => 'closed']);
        $this->daily('2026-02-03', 3_000_000);
        $this->delete(route('trading.portfolios.destroy', $this->portfolio))->assertRedirect(route('trading.index'));
        $this->assertNull($this->portfolio->fresh());
        $this->assertSame(0, PortfolioPosition::count() + PortfolioDaily::count());

        // テストデータ（回し終えた確かめ）も消せる
        $check = $this->makePortfolio(['name' => '確かめ', 'kind' => Portfolio::KIND_CHECK, 'status' => Portfolio::STATUS_STOPPED, 'stop_reason' => Portfolio::STOP_FINISHED]);
        $this->get(route('trading.show', $check))->assertSee('この運用を削除する');
        $this->delete(route('trading.portfolios.destroy', $check))->assertRedirect(route('trading.index', ['test' => 1]));
        $this->assertNull($check->fresh());
    }
}

<?php

namespace Tests\Feature;

use App\Domain\Backtest\BacktestEngine;
use App\Domain\Backtest\Num;
use App\Jobs\RunBacktestJob;
use App\Models\BacktestExport;
use App\Models\BacktestRun;
use App\Models\FetchDate;
use App\Models\FetchRun;
use App\Models\SimulationCondition;
use App\Models\Stock;
use App\Services\Backtest\BacktestPreflight;
use App\Services\Backtest\BacktestResultPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * バックテストの実行前チェック・実行・結果画面（docs/03 §2、04 §7〜10）。
 * キューは sync（その場で実行）なので、POST するとジョブまで最後まで動く。
 */
class BacktestTest extends TestCase
{
    use RefreshDatabase;

    /** 営業日 8 日（01-11 は休場日） */
    private const DAYS = ['2025-01-06', '2025-01-07', '2025-01-08', '2025-01-09', '2025-01-10', '2025-01-14', '2025-01-15', '2025-01-16'];

    private SimulationCondition $condition;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config(['services.jquants.fake' => true]);

        foreach ([
            ['10010', 'サンプル製造A', '0111', true],
            ['10030', 'サンプル小売C', '0112', true],
            ['13060', 'サンプルETF', '0109', false],
        ] as [$code, $name, $market, $common]) {
            Stock::create(['code' => $code, 'name' => $name, 'market_code' => $market, 'is_common_stock' => $common]);
        }

        $series = [
            '10010' => [100, 101, 102, 103, 104, 99, 98, 97],   // 上昇 → 01-14 に下落
            '10030' => [200, 200, 199, 201, 203, 205, 207, 209],
            '13060' => [100, 120, 140, 160, 180, 200, 220, 240], // ETF：上昇率は最大だが対象外
        ];
        foreach (self::DAYS as $i => $date) {
            FetchDate::create(['date' => $date, 'status' => FetchDate::STATUS_DONE]);
            foreach ($series as $code => $closes) {
                DB::table('daily_quotes')->insert([
                    'code' => $code, 'date' => $date,
                    'open' => $closes[$i] - 0.5, 'high' => $closes[$i] + 1, 'low' => $closes[$i] - 1, 'close' => $closes[$i], 'volume' => 1000,
                    'adj_open' => $closes[$i] - 0.5, 'adj_high' => $closes[$i] + 1, 'adj_low' => $closes[$i] - 1, 'adj_close' => $closes[$i], 'adj_volume' => 1000,
                ]);
            }
        }
        FetchDate::create(['date' => '2025-01-13', 'status' => FetchDate::STATUS_HOLIDAY]);

        $this->condition = SimulationCondition::defaults();
        $this->condition->fill([
            'name' => 'テスト条件',
            'capital' => 1_000_000, 'target_holdings' => 1, 'price_max' => 10_000,
            'buy_mas' => [['period' => 2, 'min_rate' => '0', 'weight' => '1']],
            'sell_rank_enabled' => true, 'sell_rank_n' => 1,
        ])->save();
    }

    /** @param  array<string, mixed>  $target  対象（省略すると 3 市場） */
    private function runBacktest(string $start = '2025-01-09', string $end = '2025-01-16', array $target = ['target_type' => 'markets', 'markets' => ['0111', '0112', '0113']])
    {
        return $this->post('/backtests', ['condition_id' => $this->condition->id, 'start_date' => $start, 'end_date' => $end] + $target);
    }

    public function test_実行すると結果を保存し結果画面とチャートを表示できる(): void
    {
        $response = $this->runBacktest();

        $run = BacktestRun::sole();
        $response->assertRedirect("/backtests/create?run={$run->id}");
        $this->assertSame(BacktestRun::STATUS_COMPLETED, $run->status);
        // 遡り日数 L ＝ 2 + 1 ＝ 3 営業日。01-06〜01-08 を遡り期間に使い、01-09 から始める
        $this->assertSame(5, $run->total_days); // 01-09〜01-16 の営業日（休場日を除く）
        $this->assertSame(5, $run->daily()->count());
        // 01-09 判断 → 01-10 始値で 10010 を買う。01-10 に 10030 の上昇率が上回り 10010 は 2 位（保持 1 位）
        // → 01-14 始値で 10010 を売り、空いた枠で 10030 を買う（売り → 買い）
        $this->assertSame([['buy', '10010', '2025-01-10'], ['sell', '10010', '2025-01-14'], ['buy', '10030', '2025-01-14']],
            $run->trades()->orderBy('id')->limit(3)->get()->map(fn ($t) => [$t->side, $t->code, $t->execution_date])->all());
        $this->assertGreaterThanOrEqual(1, $run->trade_count);

        $this->get("/backtests/create?run={$run->id}")->assertOk()->assertSee('完了');
        $this->getJson("/backtests/{$run->id}/status")->assertOk()->assertJsonPath('status', 'completed')->assertJsonPath('result_url', route('backtests.show', $run));
        $this->get('/backtests')->assertOk()->assertSee('テスト条件');
        $this->get("/backtests/{$run->id}")->assertOk()
            ->assertSee('サンプル製造A')
            ->assertSee('1 位／点数', false)
            ->assertSee('A：順位 2 位（保持 1 位以内）');
        $this->get("/backtests/{$run->id}/stocks/10010")->assertOk()->assertSee('サンプル製造A')->assertSee('stock-chart-data', false);
        $this->get("/conditions/{$this->condition->id}")->assertOk()->assertSee('この売買ルールのバックテスト結果');
    }

    public function test_普通株以外と対象市場外の銘柄は買わない(): void
    {
        // 対象をスタンダードだけにすると、プライムの 10010 も ETF も買わない
        $this->runBacktest(target: ['target_type' => 'markets', 'markets' => ['0112']]);

        $run = BacktestRun::sole();
        $this->assertSame(['10030'], $run->trades()->pluck('code')->unique()->values()->all());
        $this->assertSame([['type' => 'markets', 'markets' => ['0112']], 'スタンダード'], [$run->target, $run->target_label]);
    }

    public function test_対象市場にその他を選ぶとETFも買う(): void
    {
        // 13060（ETF、市場 0109）は上昇率が最大なので、その他を選べば 1 位で買う
        $this->runBacktest(target: ['target_type' => 'markets', 'markets' => ['0111', '0109']]);

        $this->assertSame('13060', BacktestRun::sole()->trades()->where('side', 'buy')->orderBy('id')->value('code'));
        $this->assertSame('プライム・その他（ETF など）', BacktestRun::sole()->target_label);
    }

    public function test_対象銘柄はその他以外の市場では普通株だけでその他はすべて(): void
    {
        Stock::create(['code' => '25935', 'name' => '優先株式', 'market_code' => '0111', 'is_common_stock' => false]);
        $codes = fn (array $markets) => Stock::universe($markets)->orderBy('code')->pluck('code')->all();

        $this->assertSame(['10010'], $codes(['0111']));                       // 優先株は入らない
        $this->assertSame(['13060'], $codes(['0109']));
        $this->assertSame(['10010', '10030', '13060'], $codes(['0111', '0112', '0109']));
    }

    public function test_銘柄セットを対象にするとセットの銘柄だけを市場に関係なく使い結果一覧に対象を出す(): void
    {
        // セットは小売 C と ETF。ETF は上昇率が最大なので 1 位で買う
        $set = \App\Models\StockSet::create(['name' => 'ETFと小売', 'method' => 'manual', 'stock_count' => 2]);
        foreach (['10030', '13060'] as $code) {
            DB::table('stock_set_items')->insert(['stock_set_id' => $set->id, 'code' => $code]);
        }
        $this->runBacktest(target: ['target_type' => 'set', 'stock_set_id' => $set->id])->assertSessionHasNoErrors();

        $run = BacktestRun::sole();
        $traded = $run->trades()->pluck('code')->unique()->values()->all();
        $this->assertContains('13060', $traded);                  // 市場「その他」の ETF も、セットに入っていれば買う
        $this->assertSame([], array_diff($traded, ['10030', '13060'])); // セットにないプライムの 10010 は買わない
        $this->assertSame('セット：ETFと小売（2）', $run->target_label);
        $this->assertSame(['10030', '13060'], $run->target['codes']); // セットを消しても分かるよう銘柄を写す

        $set->delete();
        $this->get('/backtests')->assertOk()->assertSee('対象')->assertSee('セット：ETFと小売（2）');
        $this->get("/backtests/{$run->id}")->assertOk()->assertSee('対象 セット：ETFと小売（2）');
        $this->assertSame([$run->id], $this->get('/backtests?q=ETFと小売')->viewData('runs')->pluck('id')->all());
        $this->get("/backtests/{$run->id}/days/2025-01-16")->assertOk(); // セットを消しても日ごとの表を作れる
    }

    public function test_対象の入力エラーと実行画面の初期値は前回の対象(): void
    {
        $this->runBacktest(target: ['target_type' => 'markets', 'markets' => []])->assertSessionHasErrors(['markets' => '市場を 1 つ以上選んでください']);
        $this->runBacktest(target: ['target_type' => 'set'])->assertSessionHasErrors(['stock_set_id' => '銘柄セットを選んでください']);
        $this->runBacktest(target: [])->assertSessionHasErrors('target_type');

        $this->get('/backtests/create')->assertOk()->assertViewHas('target', ['type' => 'markets', 'markets' => ['0111', '0112', '0113'], 'set_id' => null]);
        $this->runBacktest(target: ['target_type' => 'markets', 'markets' => ['0112']]);
        $this->assertSame(['0112'], $this->get('/backtests/create')->viewData('target')['markets']);
    }

    public function test_期間内に未取得の日が1日でもあれば実行しない(): void
    {
        FetchDate::where('date', '2025-01-10')->update(['status' => FetchDate::STATUS_FAILED]);

        $this->runBacktest()->assertSessionHasErrors(['run' => '2025/01/10 のうち 1 営業日が未取得です。データ管理画面で取得してから実行してください']);
        $this->assertSame(0, BacktestRun::count());
    }

    public function test_遡り日数が足りなければ開始日の目安を出して実行しない(): void
    {
        // MA2 には 3 営業日分が必要。01-07 開始だと 01-06 の 1 日しかない
        $this->runBacktest('2025-01-07')->assertSessionHasErrors(['run' => '2 日 MA の計算に 3 営業日分のデータが必要です。開始日を 2025/01/09 以降にしてください']);
    }

    public function test_データ取得中とバックテスト実行中は新しく実行しない(): void
    {
        $fetch = FetchRun::create(['status' => FetchRun::STATUS_RUNNING, 'heartbeat_at' => now()]);
        $this->runBacktest()->assertSessionHasErrors(['run' => 'データ取得中のため実行できません。取得完了後に実行してください']);
        $this->get('/backtests/create')->assertSee('データ取得中のため実行できません');
        $fetch->update(['status' => FetchRun::STATUS_COMPLETED]);

        Queue::fake();
        $this->runBacktest();
        $this->runBacktest()->assertSessionHasErrors(['run' => '実行中のバックテストがあります。終わってから実行してください']);
        $this->assertSame(1, BacktestRun::count());
        Queue::assertPushed(RunBacktestJob::class, 1);

        // バックテスト中はデータ取得も受け付けない
        $this->postJson('/fetch/start')->assertStatus(409)->assertJsonPath('message', 'バックテストを実行中です。終わってから取得してください');
    }

    public function test_待機中に中止するとその場で中止になりジョブは何もしない(): void
    {
        Queue::fake();
        $this->runBacktest();
        $run = BacktestRun::sole();

        $this->postJson("/backtests/{$run->id}/cancel")->assertOk()->assertJsonPath('status', 'cancelled');

        app(RunBacktestJob::class, ['backtestRunId' => $run->id])->handle(app(BacktestEngine::class), app(BacktestPreflight::class), app(BacktestResultPresenter::class));
        $this->assertSame(BacktestRun::STATUS_CANCELLED, $run->fresh()->status);
        $this->assertSame(0, $run->trades()->count());
    }

    public function test_実行中に中止要求が立つと判断日の区切りで止まり結果を保存しない(): void
    {
        Queue::fake();
        $this->runBacktest();
        $run = BacktestRun::sole();
        $run->update(['cancel_requested' => true]);

        (new RunBacktestJob($run->id))->handle(app(BacktestEngine::class), app(BacktestPreflight::class), app(BacktestResultPresenter::class));

        $run->refresh();
        $this->assertSame(BacktestRun::STATUS_CANCELLED, $run->status);
        $this->assertSame(1, $run->processed_days);
        $this->assertSame(0, $run->trades()->count());
        $this->assertSame(0, $run->daily()->count());
        $this->get("/backtests/{$run->id}")->assertOk()->assertSee('結果は保存されていません');
    }

    public function test_止まった実行は状況の取得時に中断扱いになる(): void
    {
        $run = BacktestRun::create([
            'condition_name' => 'x', 'condition_snapshot' => $this->condition->toSnapshot(),
            'start_date' => '2025-01-09', 'end_date' => '2025-01-16',
            'status' => BacktestRun::STATUS_RUNNING, 'heartbeat_at' => now()->subMinutes(16),
        ]);

        $this->getJson("/backtests/{$run->id}/status")->assertJsonPath('status', 'failed')->assertJsonPath('error_message', '中断されました');
    }

    public function test_条件を編集削除しても過去の結果はスナップショットのまま(): void
    {
        $this->runBacktest();
        $run = BacktestRun::sole();

        $this->condition->update(['name' => '変更後の名前', 'sell_rank_n' => 99]);
        $this->assertSame(1, $run->fresh()->condition_snapshot['sell_rank_n']);

        $this->delete("/conditions/{$this->condition->id}");
        $run->refresh();
        $this->assertNull($run->simulation_condition_id);

        $this->get('/backtests')->assertOk()->assertSee('テスト条件')->assertSee('削除済み');
        $this->get("/backtests/{$run->id}")->assertOk()->assertSee('テスト条件')->assertSee('売買ルールは削除済み')->assertDontSee('変更後の名前');
    }

    public function test_実行画面に条件ごとの選べる期間を渡す(): void
    {
        $this->get("/backtests/create?condition_id={$this->condition->id}")
            ->assertOk()
            ->assertSee('"earliest_start":"2025-01-09"', false)
            ->assertSee('"latest_end":"2025-01-16"', false);
    }

    public function test_結果詳細に成績の指標と保有日数を出し取引損益で並び替えられる(): void
    {
        $this->runBacktest();
        $run = BacktestRun::sole();

        $response = $this->get("/backtests/{$run->id}")->assertOk()
            ->assertSee('利益の合計')->assertSee('損失の合計')->assertSee('PF（利益 ÷ 損失）')
            ->assertSee('勝率')->assertSee('平均利益（勝ちの平均）')->assertSee('平均損失（負けの平均）')
            ->assertSee('最大ドローダウン')
            ->assertSee('保有日数')->assertDontSee('判断日</th>', false);

        // 10010：01-10 に買い → 01-14 に売り。間の営業日は 01-10・01-14 の 1 日差（01-13 は休場日）
        $response->assertSee('1 日');

        $events = $this->get("/backtests/{$run->id}?sort=pnl&dir=desc")->assertOk()->viewData('events');
        $pnls = $events->getCollection()->pluck('pnl')->all();
        $withPnl = array_values(array_filter($pnls, fn ($p) => $p !== null));
        $sorted = $withPnl;
        rsort($sorted);
        $this->assertSame($sorted, $withPnl);                              // 損益の大きい順
        $this->assertNotNull($pnls[0]);                                    // 損益のない買いは後ろ
        $this->assertNull(end($pnls));
    }

    public function test_売買イベントはすべての列で並べ替えられる(): void
    {
        $this->runBacktest();
        $run = BacktestRun::sole();
        $ids = fn (string $query) => $this->get("/backtests/{$run->id}?{$query}")->assertOk()->viewData('events')->getCollection();

        foreach (['execution_date', 'holding_days', 'code', 'side', 'quantity', 'price', 'pnl', 'reason'] as $key) {
            $this->assertSame($run->trades()->count(), $ids("sort={$key}&dir=asc")->count(), $key);
        }

        // 保有日数：値のある売りが先、昇順と降順で逆になる
        $asc = $ids('sort=holding_days&dir=asc')->pluck('holding_days')->filter(fn ($d) => $d !== null)->values()->all();
        $desc = $ids('sort=holding_days&dir=desc')->pluck('holding_days')->filter(fn ($d) => $d !== null)->values()->all();
        $this->assertNotEmpty($asc);
        $this->assertSame(array_reverse($asc), $desc);
        $this->assertNotNull($ids('sort=holding_days&dir=asc')->first()['holding_days']);

        // 株数の大きい順
        $quantities = $ids('sort=quantity&dir=desc')->pluck('quantity')->all();
        $sorted = $quantities;
        rsort($sorted);
        $this->assertSame($sorted, $quantities);
    }

    public function test_結果一覧は利回りで並べ替えられ売買ルール名で検索できる(): void
    {
        $this->runBacktest();
        $this->runBacktest('2025-01-10');
        [$first, $second] = BacktestRun::orderBy('id')->get()->all();
        $first->forceFill(['return_rate' => '5'])->save();
        $second->forceFill(['return_rate' => '-3'])->save();
        BacktestRun::create(['condition_name' => '別の条件', 'condition_snapshot' => [], 'start_date' => '2025-01-09', 'end_date' => '2025-01-16', 'status' => BacktestRun::STATUS_FAILED]);

        $this->get('/backtests')->assertOk()->assertSee('利回り')->assertSee('+5.00%')->assertDontSee('累積損益</a>', false);
        $order = fn (string $q) => $this->get("/backtests?{$q}")->viewData('runs')->pluck('id')->all();
        $failed = BacktestRun::where('condition_name', '別の条件')->value('id');
        $this->assertSame([$first->id, $second->id, $failed], $order('sort=return_rate&dir=desc')); // 利回りのない実行は最後
        $this->assertSame([$second->id, $first->id, $failed], $order('sort=return_rate&dir=asc'));
        $this->assertSame([$failed], $order('q=別の'));
        $this->assertCount(3, $order('sort=favorite&dir=desc'));
    }

    public function test_結果を一括削除すると売買イベントとCSVも消え実行中の結果は残す(): void
    {
        $this->runBacktest();
        $this->runBacktest('2025-01-10');
        [$first, $second] = BacktestRun::orderBy('id')->get()->all();
        Storage::fake();
        Storage::put('exports/test.csv', 'x');
        BacktestExport::create(['backtest_run_id' => $first->id, 'status' => 'completed', 'path' => 'exports/test.csv']);
        $active = BacktestRun::create(['condition_name' => '実行中', 'condition_snapshot' => [], 'start_date' => '2025-01-09', 'end_date' => '2025-01-16', 'status' => BacktestRun::STATUS_RUNNING, 'heartbeat_at' => now()]);

        $this->delete('/backtests', ['ids' => [$first->id, $active->id]])->assertRedirect()
            ->assertSessionHas('success', '1 件の結果を削除しました（待機中・実行中の 1 件は削除していません）');

        $this->assertNull(BacktestRun::find($first->id));
        $this->assertSame(0, DB::table('backtest_trades')->where('backtest_run_id', $first->id)->count());
        $this->assertSame(0, DB::table('backtest_daily')->where('backtest_run_id', $first->id)->count());
        $this->assertSame(0, BacktestExport::where('backtest_run_id', $first->id)->count());
        Storage::assertMissing('exports/test.csv');
        $this->assertNotNull($second->fresh());
        $this->assertNotNull($active->fresh());
        $this->assertNotNull($this->condition->fresh()); // 条件は消さない
    }

    public function test_結果詳細に使ったお金に対する成績を出し買えなかった件数を保存する(): void
    {
        $this->runBacktest();
        $run = BacktestRun::sole();

        $response = $this->get("/backtests/{$run->id}")->assertOk()
            ->assertSee('使ったお金に対する成績')->assertSee('利回り')->assertSee('プライム平均との差')
            ->assertSee('上位 5 回の勝ちを除いた損益')->assertSee('最大連敗数')->assertSee('売った理由ごと');
        $stats = $response->viewData('stats');

        // プライムの普通株は 10010 だけ：開始日 01-09 の終値 103 → 終了日 01-16 の終値 97 ＝ −5.83%
        $this->assertSame(['-5.83', 1], [Num::round($stats['market_rate'], 2), $stats['market_count']]);
        $this->assertNotNull($run->missed_buy_count);
        $this->assertSame(1, $stats['by_reason']['A']['count']);
    }

    public function test_取引に結果の中のNoを振り売りは買いと同じNoで検索とチャートと日ごとの様子に出す(): void
    {
        $this->runBacktest();
        $run = BacktestRun::sole();
        // 01-10 に 10010 を買い（No.1）、01-14 に売って 10030 を買う（No.2）
        $events = $this->get("/backtests/{$run->id}")->assertOk()->assertSee('#37', false)->viewData('events');
        $byTrade = collect($events->items())->map(fn ($e) => [$e['side'], $e['code'], $e['no']])->take(3)->all();
        $this->assertSame([['buy', '10010', 1], ['sell', '10010', 1], ['buy', '10030', 2]], $byTrade);

        // 「#1」「No.1」でその No の買いと売りだけ。数字だけは今までどおり銘柄コード
        foreach (['#1', 'No.1', 'no 1'] as $q) {
            $found = $this->get("/backtests/{$run->id}?q=".urlencode($q))->viewData('events');
            $this->assertSame([['buy', '10010'], ['sell', '10010']], collect($found->items())->map(fn ($e) => [$e['side'], $e['code']])->all(), $q);
        }
        $this->assertSame(0, $this->get("/backtests/{$run->id}?q=".urlencode('#999'))->viewData('events')->total());
        $this->assertGreaterThan(0, $this->get("/backtests/{$run->id}?q=10010")->viewData('events')->total());

        // 個別銘柄チャート：No、買ったときの順位・点数、約定日から日ごとの様子へのリンク
        $this->get("/backtests/{$run->id}/stocks/10010")->assertOk()
            ->assertSee('買ったときの順位・点数')->assertSee('1 位')
            ->assertSee(route('backtests.show', [$run, 'day' => '2025-01-10']).'#day', false)
            ->assertSee(route('backtests.show', [$run, 'day' => '2025-01-14']).'#day', false);
        // 日ごとの様子：この日の動きに No
        $this->get("/backtests/{$run->id}/days/2025-01-14")->assertOk()->assertSee('売った No.1')->assertSee('買った No.2');
    }

    public function test_月あたり利回りを結果一覧と詳細に出し一覧で並び替えられる(): void
    {
        $this->runBacktest();                        // 5 営業日
        $this->runBacktest('2025-01-09', '2025-01-10'); // 2 営業日
        [$long, $short] = BacktestRun::orderBy('id')->get()->all();
        $long->update(['return_rate' => 2]);  // 月あたり 2 × 20 ÷ 5 ＝ 8%
        $short->update(['return_rate' => 1]); // 月あたり 1 × 20 ÷ 2 ＝ 10%

        $this->assertSame('8.00', Num::round($long->fresh()->monthlyReturn(), 2));
        $this->get('/backtests')->assertOk()->assertSee('月あたり利回り')->assertSee('8.00%')->assertSee('10.00%');
        $ids = fn (string $dir) => collect($this->get("/backtests?sort=monthly_return&dir={$dir}")->viewData('runs')->items())->pluck('id')->all();
        $this->assertSame([$short->id, $long->id], $ids('desc'));
        $this->assertSame([$long->id, $short->id], $ids('asc'));

        $stats = $this->get("/backtests/{$long->id}")->assertOk()->assertSee('月あたり利回り')->viewData('stats');
        $this->assertSame(5, $stats['business_days']);
        $this->assertSame(Num::round(bcdiv(bcmul($stats['return_rate'], '20', Num::SCALE), '5', Num::SCALE), 6), Num::round($stats['monthly_return'], 6));
    }

    public function test_比べる相手は対象と期間の等金額平均で株価の範囲で絞った版とプライム平均も出す(): void
    {
        // 株価下限 150 円：開始日 01-09 の終値は 10010 が 103 円（範囲外）、10030 が 201 円（範囲内）
        $this->condition->update(['price_min' => 150]);
        $this->runBacktest();
        $run = BacktestRun::sole();

        $response = $this->get("/backtests/{$run->id}")->assertOk()
            ->assertSee('対象の平均の上昇率')->assertSee('対象の平均（株価 150〜10,000 円）')->assertSee('参考：プライム平均との差');
        $stats = $response->viewData('stats');

        // 対象（3 市場の普通株）：10010 は 103 → 97（−5.83%）、10030 は 201 → 209（+3.98%）。平均 −0.92%
        $this->assertSame(['-0.92', 2], [Num::round($stats['target_rate'], 2), $stats['target_count']]);
        // 株価の範囲で絞る：10030 だけ
        $this->assertSame(['3.98', 1], [Num::round($stats['target_band_rate'], 2), $stats['target_band_count']]);
        $this->assertSame(['-5.83', 1], [Num::round($stats['market_rate'], 2), $stats['market_count']]);
        $this->assertSame(bcsub($stats['return_rate'], $stats['target_rate'], Num::SCALE), $stats['target_excess']);

        // 対象が銘柄セットなら、そのセットの銘柄だけで出す
        $set = \App\Models\StockSet::create(['name' => '1 銘柄', 'method' => 'manual', 'stock_count' => 1]);
        $set->items()->create(['code' => '10010']);
        $this->runBacktest(target: ['target_type' => 'set', 'stock_set_id' => $set->id]);
        $stats = $this->get('/backtests/'.BacktestRun::latest('id')->first()->id)->viewData('stats');
        $this->assertSame(['-5.83', 1], [Num::round($stats['target_rate'], 2), $stats['target_count']]);
        $this->assertSame([null, 0], [$stats['target_band_rate'], $stats['target_band_count']]);
    }

    public function test_完了時に使ったお金と利回りを保存し空の結果はコマンドで埋める(): void
    {
        $this->runBacktest();
        $run = BacktestRun::sole();
        $stats = $this->get("/backtests/{$run->id}")->viewData('stats');

        // 結果詳細と同じ値を保存する
        $this->assertSame(Num::round($stats['capital_used'], 2), Num::round((string) $run->capital_used, 2));
        $this->assertSame(Num::round($stats['return_rate'], 4), Num::round((string) $run->return_rate, 4));

        // 列を足す前の結果を想定して空にし、コマンドで埋め直す
        $saved = [(string) $run->capital_used, (string) $run->return_rate];
        $run->forceFill(['capital_used' => null, 'return_rate' => null])->save();
        $this->artisan('backtest:fill-return-rates')->expectsOutputToContain('1 件の結果に利回りを埋めます')->assertSuccessful();
        $run->refresh();
        $this->assertSame($saved, [(string) $run->capital_used, (string) $run->return_rate]);
    }

    public function test_利確損切りは日中の安値で判定して日中に売る(): void
    {
        // 10010 を 01-10 の寄付 103.5 で買う。損切り 0.5% の線は 102.98。01-14 は寄付 98.5 で線を越えている → 寄付で売る
        $this->condition->fill(['sell_rank_enabled' => false, 'sell_bracket_enabled' => true, 'sell_stop_loss_pct' => '0.5'])->save();
        $this->runBacktest();

        $sell = BacktestRun::sole()->trades()->where('side', 'sell')->orderBy('id')->first();
        $this->assertSame(['10010', '2025-01-14', '2025-01-14', 'intraday'], [$sell->code, $sell->decision_date, $sell->execution_date, $sell->timing]);
        $this->assertSame(0, bccomp('98.5', (string) $sell->price, 6));
        $this->get('/backtests/'.BacktestRun::sole()->id)->assertOk()->assertSee('F：日中に損切り');
    }

    public function test_売買イベントは50件ずつのページ分けと約定日で絞り込める(): void
    {
        $this->runBacktest();
        $run = BacktestRun::sole();

        $events = $this->get("/backtests/{$run->id}")->viewData('events');
        $this->assertSame(50, $events->perPage());
        $this->assertSame($run->trades()->count(), $events->total());

        $filtered = $this->get("/backtests/{$run->id}?date=2025-01-14")->assertOk()->viewData('events');
        $this->assertSame($run->trades()->where('execution_date', '2025-01-14')->count(), $filtered->total());
        $this->assertSame(['2025-01-14'], $filtered->getCollection()->pluck('execution_date')->unique()->values()->all());

        $this->get("/backtests/{$run->id}?q=サンプル小売")->assertOk()->assertSee('サンプル小売C');
        $this->get("/backtests/{$run->id}?date=bad")->assertOk(); // 形式が違う日付は無視
    }

    public function test_お気に入りは初期表示だけ上にまとめて並び替えたときはその列の順(): void
    {
        $this->runBacktest();
        $this->runBacktest('2025-01-10');
        $this->runBacktest('2025-01-14');
        [$first, $second, $third] = BacktestRun::orderBy('id')->get()->all();

        $this->post("/backtests/{$first->id}/favorite")->assertRedirect();
        $this->assertTrue($first->fresh()->is_favorite);

        // 初期表示：お気に入り（first）が上、残りは新しい順
        $this->assertSame([$first->id, $third->id, $second->id], $this->get('/backtests')->viewData('runs')->pluck('id')->all());
        // 並び替え：お気に入りも含めてその列の順（実行日時の新しい順）
        $this->assertSame([$third->id, $second->id, $first->id], $this->get('/backtests?sort=created_at&dir=desc')->viewData('runs')->pluck('id')->all());
        $this->assertSame([$first->id, $second->id, $third->id], $this->get('/backtests?sort=period&dir=asc')->viewData('runs')->pluck('id')->all());

        $this->post("/backtests/{$first->id}/favorite");
        $this->assertFalse($first->fresh()->is_favorite);
    }

    public function test_結果一覧から実行ボタンと取引回数の列をなくした(): void
    {
        $this->runBacktest();

        $this->get('/backtests')->assertOk()
            ->assertDontSee('バックテストを実行</a>', false)
            ->assertDontSee('取引回数')
            ->assertDontSee('勝ち／負け');
    }

    public function test_累積損益グラフに確定損益の線のデータも渡す(): void
    {
        $this->runBacktest();
        $run = BacktestRun::sole();

        $chart = $this->get("/backtests/{$run->id}")->assertOk()->viewData('chart');
        $last = end($chart);
        $this->assertArrayHasKey('realized', $chart[0]);
        $this->assertSame((int) round((float) $run->realized_pnl), $last['realized']);
        $this->assertSame((int) round((float) $run->final_cumulative_pnl), $last['cumulative']);
    }

    public function test_CSVを作成してダウンロードできる(): void
    {
        $this->runBacktest();
        $run = BacktestRun::sole();

        // キューは sync なので、POST した時点で作成まで終わる
        $this->postJson("/backtests/{$run->id}/export")->assertOk()->assertJsonPath('export.status', 'completed')->assertJsonPath('export.mismatch', false);
        $this->getJson("/backtests/{$run->id}/export")->assertJsonPath('export.download_url', route('backtests.export.download', $run));

        $response = $this->get("/backtests/{$run->id}/export/download")->assertOk();
        $this->assertStringContainsString('backtest_'.$run->id.'_テスト条件_20250109-20250116.csv', urldecode($response->headers->get('content-disposition')));

        $csv = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF判断日,銘柄コード,銘柄名,市場,順位,通過銘柄数,判断日の終値,MA1_期間,MA1_最低上昇率,MA1_上昇率", $csv);
        $rows = array_map(fn ($line) => str_getcsv($line, escape: ''), array_slice(explode("\n", trim($csv)), 1));
        $headers = str_getcsv(substr(strtok($csv, "\n"), 3), escape: '');
        $rows = array_map(fn ($r) => array_combine($headers, $r), $rows);

        // 01-09 判断で 10010 を買い、01-14 に売った行：買いと売りが同じ行に並ぶ
        $bought = array_values(array_filter($rows, fn ($r) => $r['判断日'] === '2025/01/09' && $r['銘柄コード'] === '1001'))[0];
        $this->assertSame(['買い', '2025/01/10', '売り', '2025/01/14', '1'], [$bought['判定'], $bought['買い約定日'], $bought['売りの区分'], $bought['売り約定日'], $bought['保有日数']]);
        $this->assertSame('2', $bought['MA1_期間']);
        $this->assertSame('0', $bought['MA1_最低上昇率']);
        // ETF は対象外なので出ない
        $this->assertEmpty(array_filter($rows, fn ($r) => $r['銘柄コード'] === '1306'));
        // 通過して買わなかった行もある
        $this->assertNotEmpty(array_filter($rows, fn ($r) => $r['判定'] === '買わず' && $r['買わなかった理由'] !== ''));
    }

    public function test_データ取得中はCSVを作成しない(): void
    {
        $this->runBacktest();
        $run = BacktestRun::sole();
        FetchRun::create(['status' => FetchRun::STATUS_RUNNING, 'heartbeat_at' => now()]);

        $this->postJson("/backtests/{$run->id}/export")->assertStatus(409)->assertJsonPath('export', null);
        $this->get("/backtests/{$run->id}/export/download")->assertNotFound();
    }
}

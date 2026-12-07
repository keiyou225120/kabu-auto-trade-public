<?php

namespace Tests\Feature;

use App\Models\StockSet;
use App\Models\Stock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 銘柄セット（docs/01 §10、04 §17）
 */
class StockSetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        foreach ([
            ['10010', 'サンプル製造A', '0111', true, '3600'],
            ['10020', 'サンプル製造B', '0111', true, '3600'],
            ['10030', 'サンプル小売C', '0112', true, '6100'],
            ['13060', 'サンプルETF', '0109', false, '9999'],
            ['25935', '優先株式', '0111', false, '3050'],
        ] as [$code, $name, $market, $common, $sector]) {
            Stock::create(['code' => $code, 'name' => $name, 'market_code' => $market, 'is_common_stock' => $common, 'sector33_code' => $sector]);
        }
        foreach (['2025-01-06' => 100, '2025-01-07' => 110, '2025-01-08' => 121] as $date => $close) {
            foreach (['10010' => 1, '10020' => 2, '13060' => 0.5] as $code => $k) {
                DB::table('daily_quotes')->insert(['code' => $code, 'date' => $date, 'adj_close' => $close * $k, 'close' => $close * $k]);
            }
        }
    }

    public function test_データ管理画面から入り全銘柄を選べる登録画面を開ける(): void
    {
        $this->get('/data')->assertOk()->assertSee('データ管理')->assertSee('銘柄セット')->assertSee(route('stock-sets.create'), false);
        $response = $this->get('/stock-sets/create')->assertOk()->assertSee('stock-set-data', false);
        $this->assertCount(5, $response->viewData('stocks')); // 普通株以外も含む全銘柄
        $this->assertSame(242.0, collect($response->viewData('stocks'))->firstWhere('code', '10020')['close']); // 最新の終値
    }

    public function test_選んだ銘柄を1つのセットとして保存し中身は変えられず名前とメモは変えられる(): void
    {
        $this->post('/stock-sets', ['name' => 'ETFと製造', 'memo' => 'テスト', 'codes' => '13060,10010', 'save_as' => 'single', 'method' => 'manual'])
            ->assertRedirect()->assertSessionHas('success', '銘柄セット「ETFと製造」（2 件）を登録しました');

        $set = StockSet::sole();
        $this->assertSame(['10010', '13060'], $set->codes());
        $this->assertSame([StockSet::METHOD_MANUAL, null, 2], [$set->method, $set->seed, $set->stock_count]);
        $this->get("/stock-sets/{$set->id}")->assertOk()->assertSee('サンプルETF')->assertSee('手で選んだ');

        $this->put("/stock-sets/{$set->id}", ['name' => '改名', 'memo' => '新しいメモ', 'codes' => '10030'])->assertRedirect();
        $set->refresh();
        $this->assertSame(['改名', '新しいメモ'], [$set->name, $set->memo]);
        $this->assertSame(['10010', '13060'], $set->codes()); // 中身は変わらない
    }

    public function test_無作為に選んだときは種を記録する(): void
    {
        $picked = $this->postJson('/stock-sets/pick', ['codes' => ['10010', '10020', '10030', '13060'], 'count' => 2, 'seed' => 99])->assertOk()->json();
        $this->assertSame(99, $picked['seed']);
        $this->assertCount(2, $picked['codes']);
        $this->assertSame($picked, $this->postJson('/stock-sets/pick', ['codes' => ['13060', '10030', '10020', '10010'], 'count' => 2, 'seed' => 99])->json());

        $this->post('/stock-sets', ['name' => '無作為2件', 'codes' => implode(',', $picked['codes']), 'save_as' => 'single', 'method' => 'random', 'seed' => 99, 'random_count' => 2]);
        $set = StockSet::sole();
        $this->assertSame([StockSet::METHOD_RANDOM, 99], [$set->method, (int) $set->seed]);
        $this->assertSame('無作為に 2 件（種 99）', $set->methodLabel());

        // 無作為 2 件＋手で選んだ 1 件
        $this->post('/stock-sets', ['name' => '混合', 'codes' => implode(',', [...$picked['codes'], '25935']), 'save_as' => 'single', 'method' => 'mixed', 'seed' => 99, 'random_count' => 2]);
        $this->assertSame('無作為に 2 件（種 99）＋手で選んだ 1 件', StockSet::where('name', '混合')->sole()->methodLabel());
    }

    public function test_作り方の記録をメモに書き足す(): void
    {
        $this->post('/stock-sets', ['name' => '記録つき', 'memo' => '下げ相場用', 'codes' => '10010,10020', 'save_as' => 'single', 'method' => 'manual',
            'history' => "・上から 1 件（市場＝プライム）：1 件\n・手で選んだ：1 件（1002 サンプル製造B）"]);

        $this->assertSame("下げ相場用\n\n【作り方の記録】\n・上から 1 件（市場＝プライム）：1 件\n・手で選んだ：1 件（1002 サンプル製造B）", StockSet::sole()->memo);
        $this->get('/stock-sets/'.StockSet::sole()->id)->assertSee('【作り方の記録】');
    }

    public function test_K組に分けて保存すると重ならないセットが組の数だけできる(): void
    {
        $this->post('/stock-sets', ['name' => '組分け', 'codes' => '10010,10020,10030,13060,25935', 'save_as' => 'split', 'method' => 'manual', 'groups' => 2, 'seed' => 7])
            ->assertRedirect('/stock-sets')->assertSessionHas('success', '2 組の銘柄セットを登録しました（種 7）');

        $sets = StockSet::orderBy('name')->get();
        $this->assertSame(['組分け-1', '組分け-2'], $sets->pluck('name')->all());
        $this->assertSame([3, 2], $sets->pluck('stock_count')->all());
        $this->assertSame([], array_intersect($sets[0]->codes(), $sets[1]->codes()));
        $this->assertSame('2 組に分けた 1 組目（種 7）', $sets[0]->methodLabel());
    }

    public function test_入力エラー(): void
    {
        StockSet::create(['name' => '既存', 'method' => 'manual', 'stock_count' => 0]);
        $base = ['name' => '新しい', 'codes' => '10010', 'save_as' => 'single', 'method' => 'manual'];

        $this->post('/stock-sets', ['codes' => ''] + $base)->assertSessionHasErrors(['codes' => '銘柄を 1 件以上選んでください']);
        $this->post('/stock-sets', ['codes' => '99990'] + $base)->assertSessionHasErrors('codes');
        $this->post('/stock-sets', ['name' => '既存'] + $base)->assertSessionHasErrors('name');
        $this->post('/stock-sets', ['save_as' => 'split', 'groups' => 3, 'codes' => '10010,10020'] + $base)->assertSessionHasErrors(['groups' => '組数は、選んだ銘柄の数（2 件）以下にしてください']);
        StockSet::create(['name' => '新しい-1', 'method' => 'manual', 'stock_count' => 0]);
        $this->post('/stock-sets', ['save_as' => 'split', 'groups' => 2, 'codes' => '10010,10020'] + $base)->assertSessionHasErrors('name');
        $this->assertSame(2, StockSet::count());
    }

    public function test_複製すると中身を選んだ状態で登録画面を開く(): void
    {
        $this->post('/stock-sets', ['name' => '元', 'codes' => '10010,10030', 'save_as' => 'single', 'method' => 'manual']);
        $set = StockSet::sole();

        $response = $this->get("/stock-sets/create?copy_from={$set->id}")->assertOk()->assertSee('「元」の中身');
        $this->assertSame(['10010', '10030'], $response->viewData('selected'));
    }

    public function test_一覧の並べ替え検索と一括削除で中身も消える(): void
    {
        $this->post('/stock-sets', ['name' => 'Aセット', 'codes' => '10010', 'save_as' => 'single', 'method' => 'manual']);
        $this->post('/stock-sets', ['name' => 'Bセット', 'codes' => '10010,10020', 'save_as' => 'single', 'method' => 'manual']);
        $names = fn (string $q) => $this->get("/stock-sets?{$q}")->assertOk()->viewData('sets')->pluck('name')->all();

        $this->assertSame(['Bセット', 'Aセット'], $names('sort=stock_count&dir=desc'));
        $this->assertSame(['Aセット'], $names('q=A'));

        $ids = StockSet::pluck('id')->all();
        $this->from('/stock-sets')->delete('/stock-sets', ['ids' => $ids])->assertSessionHas('success', '2 件の銘柄セットを削除しました');
        $this->assertSame(0, DB::table('stock_set_items')->count());
    }

    public function test_期間中の上昇率(): void
    {
        $rates = $this->getJson('/stock-sets/returns?from=2025-01-06&to=2025-01-08')->assertOk()->json('rates');
        $this->assertSame(['10010' => 21, '10020' => 21, '13060' => 21], array_map('intval', $rates));
        $this->getJson('/stock-sets/returns?from=2025-01-08&to=2025-01-06')->assertStatus(422);
    }
}

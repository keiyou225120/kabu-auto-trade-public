<?php

namespace Tests\Feature;

use App\Models\Stock;
use App\Services\JQuants\JQuantsClientInterface;
use App\Services\MarketData\StockHistoryImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

/**
 * 過去の銘柄一覧から市場区分の履歴を作り、上場廃止の銘柄も stocks に入れる（2026-11-18、検証データの偏りを直す）
 */
class StockHistoryTest extends TestCase
{
    use RefreshDatabase;

    private function stock(string $code, string $market, string $name = 'A'): array
    {
        return ['code' => $code, 'name' => $name, 'market_code' => $market, 'market_name' => $market, 'sector17_code' => '1', 'sector33_code' => '3650', 'scale_category' => null];
    }

    public function test_区分が変わったら区間を分け上場廃止の銘柄も加え取り込んだ日は二度取らない(): void
    {
        $lists = [
            '2022-04-01' => [$this->stock('10010', '0101'), $this->stock('20020', '0101', '廃止した会社')],
            '2022-04-04' => [$this->stock('10010', '0111'), $this->stock('20020', '0112', '廃止した会社')],
            '2022-04-05' => [$this->stock('10010', '0111')],                                   // 20020 は上場廃止
        ];
        $client = Mockery::mock(JQuantsClientInterface::class);
        $client->shouldReceive('listedStocks')->times(3)->andReturnUsing(fn ($date) => $lists[$date]);
        $this->app->instance(JQuantsClientInterface::class, $client);
        Stock::create(['code' => '10010', 'name' => '今の会社', 'market_code' => '0111', 'is_common_stock' => true, 'last_seen_on' => '2026-11-18']);

        $importer = app(StockHistoryImporter::class);
        foreach (array_keys($lists) as $date) {
            $importer->importDay($date);
        }
        $this->assertNull($importer->importDay('2022-04-05'));

        $this->assertSame([
            ['10010', '0101', '2022-04-01', '2022-04-01'], ['10010', '0111', '2022-04-04', '2022-04-05'],
            ['20020', '0101', '2022-04-01', '2022-04-01'], ['20020', '0112', '2022-04-04', '2022-04-04'],
        ], DB::table('stock_market_periods')->orderBy('code')->orderBy('start_date')->get()->map(fn ($p) => [$p->code, $p->market_code, $p->start_date, $p->end_date])->all());
        // 上場廃止の銘柄は最後に載った日の情報で入る（普通株の見分けも同じ）。今の銘柄は変えない
        $this->assertSame(['廃止した会社', '0112', true, '2022-04-04'], [Stock::find('20020')->name, Stock::find('20020')->market_code, Stock::find('20020')->is_common_stock, Stock::find('20020')->last_seen_on]);
        $this->assertSame('今の会社', Stock::find('10010')->name);
    }

    public function test_新しい日を先に取り込んだあとで古い日を足しても区間が正しく作られる(): void
    {
        // 10 年データで、2021 年以降の区間がある銘柄に、2016〜2021 年の日を後から足したときの不具合（2026-11-26）
        $lists = [
            '2022-04-04' => [$this->stock('10010', '0111')],
            '2022-04-05' => [$this->stock('10010', '0111')],
            '2017-01-04' => [$this->stock('10010', '0102')],   // 二部
            '2018-01-04' => [$this->stock('10010', '0101')],   // 一部に上がった
            '2019-01-04' => [$this->stock('10010', '0101')],
            '2017-06-01' => [$this->stock('10010', '0102')],   // 間を後から足す
        ];
        $client = Mockery::mock(JQuantsClientInterface::class);
        $client->shouldReceive('listedStocks')->andReturnUsing(fn ($date) => $lists[$date]);
        $this->app->instance(JQuantsClientInterface::class, $client);
        $importer = app(StockHistoryImporter::class);
        foreach (array_keys($lists) as $date) {
            $importer->importDay($date);
        }

        $this->assertSame([
            ['0102', '2017-01-04', '2017-06-01'], ['0101', '2018-01-04', '2019-01-04'], ['0111', '2022-04-04', '2022-04-05'],
        ], DB::table('stock_market_periods')->orderBy('start_date')->get()->map(fn ($p) => [$p->market_code, $p->start_date, $p->end_date])->all());
    }

    public function test_前後の区間と同じ区分なら1つにつなぐ(): void
    {
        $periods = collect([
            (object) ['id' => 1, 'market_code' => '0101', 'start_date' => '2018-01-04', 'end_date' => '2018-06-01'],
            (object) ['id' => 2, 'market_code' => '0101', 'start_date' => '2019-01-04', 'end_date' => '2021-12-30'],
        ]);
        $this->assertSame(['update' => [1 => ['end_date' => '2021-12-30']], 'delete' => 2, 'insert' => false], StockHistoryImporter::place($periods, '0101', '2018-09-03'));
        $this->assertSame(['update' => [], 'delete' => null, 'insert' => false], StockHistoryImporter::place($periods, '0101', '2018-03-01')); // 区間の中
        $this->assertSame(['update' => [], 'delete' => null, 'insert' => true], StockHistoryImporter::place($periods, '0102', '2018-09-03'));  // 違う区分
    }

    public function test_作り直しは区分の履歴を消して取得済みの日を古い順に取り込み直す(): void
    {
        foreach (['2022-04-04', '2022-04-05'] as $d) {
            \App\Models\FetchDate::create(['date' => $d, 'status' => \App\Models\FetchDate::STATUS_DONE]);
        }
        DB::table('stock_market_periods')->insert(['code' => '10010', 'market_code' => '9999', 'start_date' => '2022-04-04', 'end_date' => '2022-04-05']);
        DB::table('stock_list_dates')->insert(['date' => '2022-04-04', 'stock_count' => 1]);
        $client = Mockery::mock(JQuantsClientInterface::class);
        $client->shouldReceive('listedStocks')->twice()->andReturn([$this->stock('10010', '0111')]);
        $this->app->instance(JQuantsClientInterface::class, $client);

        $this->artisan('stocks:history --rebuild')->assertSuccessful();
        $this->assertSame([['0111', '2022-04-04', '2022-04-05']], DB::table('stock_market_periods')->get()->map(fn ($p) => [$p->market_code, $p->start_date, $p->end_date])->all());
        $this->assertSame(2, DB::table('stock_list_dates')->count());
    }
}

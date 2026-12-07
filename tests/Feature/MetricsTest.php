<?php

namespace Tests\Feature;

use App\Models\FetchRun;
use App\Models\MetricsRun;
use App\Models\Stock;
use App\Services\MarketData\FetchRange;
use App\Services\MarketData\MetricsCoordinator;
use Carbon\CarbonImmutable;
use App\Services\MarketData\MarketDataJobGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 事前計算（daily_metrics）の作り直し・画面の欄・二重起動の防止（docs/03 §14）
 */
class MetricsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Stock::create(['code' => '10010', 'name' => 'A', 'market_code' => '0111', 'is_common_stock' => true]);
        Stock::create(['code' => '13060', 'name' => 'ETF', 'market_code' => '0109', 'is_common_stock' => false]);
        foreach (range(1, 30) as $i) {
            $date = now()->setDate(2025, 1, 1)->addDays($i)->format('Y-m-d');
            foreach (['10010' => 100, '13060' => 200] as $code => $base) {
                DB::table('daily_quotes')->insert(['code' => $code, 'date' => $date, 'adj_open' => $base + $i - 0.5, 'adj_high' => $base + $i + 1, 'adj_low' => $base + $i - 1, 'adj_close' => $base + $i, 'adj_volume' => 1000]);
            }
        }
    }

    public function test_コマンドで全銘柄の全日を作り直し何度実行しても行が重ならない(): void
    {
        $this->artisan('metrics:build')->assertSuccessful();
        $this->artisan('metrics:build')->assertSuccessful();

        $this->assertSame(60, DB::table('daily_metrics')->count());
        $row = DB::table('daily_metrics')->where('code', '10010')->where('date', '2025-01-10')->first();
        $this->assertEqualsWithDelta(107.0, $row->ma5, 1e-9); // 1/10 は 9 日目。直近 5 日の終値 105〜109 の平均
        $this->assertSame(MetricsRun::STATUS_COMPLETED, MetricsRun::latest('id')->value('status'));
        $this->get('/data')->assertOk()->assertSee('事前計算')->assertSee('60 行');
    }

    public function test_データ取得中は計算せず計算中はデータ取得を始めない(): void
    {
        FetchRun::create(['status' => FetchRun::STATUS_RUNNING, 'started_at' => now(), 'heartbeat_at' => now()]);
        $this->postJson('/metrics/build')->assertStatus(409)->assertJsonPath('message', 'データ取得中です。取得が終わると自動で計算します');

        FetchRun::query()->delete();
        MetricsRun::create(['status' => MetricsRun::STATUS_RUNNING, 'started_at' => now(), 'heartbeat_at' => now()]);
        $this->assertSame('事前計算を実行中です。終わってから取得してください', app(MarketDataJobGuard::class)->busyReason());
        $this->postJson('/metrics/build')->assertStatus(409)->assertJsonPath('message', '事前計算を実行中です');
        $this->getJson('/metrics/status')->assertOk()->assertJsonPath('running', true);
    }

    /** daily_metrics の全行（比べる用） */
    private function table(): array
    {
        return DB::table('daily_metrics')->orderBy('code')->orderBy('date')->get()->map(fn ($r) => (array) $r)->all();
    }

    public function test_必要な行だけ計算し直してもすべて作り直したのと同じになり新しい日足がなければ始めない(): void
    {
        $coordinator = app(MetricsCoordinator::class);
        $this->assertSame(MetricsRun::MODE_FULL, $coordinator->startChanged(sync: true)->mode); // 一度も計算していなければ、すべて作り直す
        $this->assertNull($coordinator->startChanged(sync: true));                              // 新しい日足がなければ始めない

        // 新しい日を 2 日足し、10010 は過去の値も直す（株式分割で調整後の株価が直された場合）
        $this->travel(1)->minutes();
        foreach (['2025-02-01' => 131, '2025-02-02' => 125] as $date => $close) {
            foreach (['10010' => 0, '13060' => 100] as $code => $add) {
                DB::table('daily_quotes')->insert(['code' => $code, 'date' => $date, 'adj_open' => $close + $add - 0.5, 'adj_high' => $close + $add + 1,
                    'adj_low' => $close + $add - 1, 'adj_close' => $close + $add, 'adj_volume' => 1000, 'updated_at' => now()]);
            }
        }
        DB::table('daily_quotes')->where('code', '10010')->where('date', '2025-01-05')->update(['adj_close' => 99, 'updated_at' => now()]);

        $run = $coordinator->startChanged(sync: true);
        $this->assertSame([MetricsRun::MODE_CHANGED, MetricsRun::STATUS_COMPLETED, 2], [$run->mode, $run->status, $run->total_stocks]);
        $changed = $this->table();
        $coordinator->start(sync: true); // すべて作り直す
        $this->assertSame($this->table(), $changed);
        $this->assertSame(64, count($changed));
    }

    public function test_公開時刻より前の取得では今日を対象にしない(): void
    {
        config(['services.jquants.delay_weeks' => 0, 'services.jquants.publish_time' => '17:00']);
        $this->assertSame('2026-11-17', FetchRange::current(CarbonImmutable::parse('2026-11-18 16:59', 'Asia/Tokyo'))->to->toDateString());
        $this->assertSame('2026-11-18', FetchRange::current(CarbonImmutable::parse('2026-11-18 17:00', 'Asia/Tokyo'))->to->toDateString());
    }
}

<?php

namespace Tests\Feature;

use App\Models\BacktestRun;
use App\Models\FetchDate;
use App\Models\FetchRun;
use App\Models\SimulationCondition;
use App\Models\Stock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * backtest:run-all（条件と期間の組み合わせを順番にバックテストする）
 */
class RunAllBacktestsCommandTest extends TestCase
{
    use RefreshDatabase;

    private const DAYS = ['2025-01-06', '2025-01-07', '2025-01-08', '2025-01-09', '2025-01-10', '2025-01-14', '2025-01-15', '2025-01-16'];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.jquants.fake' => true]);
        Stock::create(['code' => '10010', 'name' => 'サンプル製造A', 'market_code' => '0111', 'is_common_stock' => true]);
        foreach (self::DAYS as $i => $date) {
            FetchDate::create(['date' => $date, 'status' => FetchDate::STATUS_DONE]);
            $close = 100 + $i;
            DB::table('daily_quotes')->insert([
                'code' => '10010', 'date' => $date, 'open' => $close - 0.5, 'close' => $close,
                'adj_open' => $close - 0.5, 'adj_high' => $close + 1, 'adj_low' => $close - 1, 'adj_close' => $close, 'adj_volume' => 1000,
            ]);
        }

        $buyMas = [['period' => 2, 'min_rate' => '0', 'weight' => '1']];
        SimulationCondition::factory()->create(['name' => 'R1 テスト', 'buy_mas' => $buyMas]);
        SimulationCondition::factory()->create(['name' => 'R2 テスト', 'buy_mas' => $buyMas]);
        SimulationCondition::factory()->create(['name' => '対象外の条件', 'buy_mas' => $buyMas]);
    }

    public function test_名前がRで始まる条件と指定期間を順番に実行し実行できない組み合わせは飛ばす(): void
    {
        // 2 つ目の期間は遡り日数が足りず実行できない
        $this->artisan('backtest:run-all', ['--period' => ['2025-01-09:2025-01-16', '2025-01-07:2025-01-16']])
            ->expectsOutputToContain('2 条件 × 2 期間 ＝ 4 件を順番に実行します')
            ->expectsOutputToContain('[1/4] R1 テスト／2025/01/09〜2025/01/16：完了')
            ->expectsOutputToContain('[2/4] R1 テスト／2025/01/07〜2025/01/16：実行できないため飛ばします')
            ->expectsOutputToContain('[3/4] R2 テスト／2025/01/09〜2025/01/16：完了')
            ->assertSuccessful();

        $this->assertSame(2, BacktestRun::where('status', BacktestRun::STATUS_COMPLETED)->count());
        $this->assertSame(['R1 テスト', 'R2 テスト'], BacktestRun::orderBy('id')->pluck('condition_name')->all());
    }

    public function test_キューに入れずその場で実行する(): void
    {
        Queue::fake(); // ワーカーがいなくても終わる（キューには何も入らない）

        $this->artisan('backtest:run-all', ['--condition' => [SimulationCondition::where('name', '対象外の条件')->value('id')], '--period' => ['2025-01-09:2025-01-16']])
            ->assertSuccessful();

        $this->assertSame(BacktestRun::STATUS_COMPLETED, BacktestRun::sole()->status);
        Queue::assertNothingPushed();
    }

    public function test_prefixで名前の頭文字を変えられる(): void
    {
        SimulationCondition::factory()->create(['name' => 'S1 テスト', 'buy_mas' => [['period' => 2, 'min_rate' => '0', 'weight' => '1']]]);

        $this->artisan('backtest:run-all', ['--prefix' => 'S', '--period' => ['2025-01-09:2025-01-16']])
            ->expectsOutputToContain('1 条件 × 1 期間 ＝ 1 件を順番に実行します')
            ->expectsOutputToContain('[1/1] S1 テスト／2025/01/09〜2025/01/16：完了')
            ->assertSuccessful();

        $this->assertSame(['S1 テスト'], BacktestRun::pluck('condition_name')->all());
    }

    public function test_dry_runは実行しない(): void
    {
        $this->artisan('backtest:run-all', ['--dry-run' => true])
            ->expectsOutputToContain('2 条件 × 3 期間 ＝ 6 件を順番に実行します')
            ->expectsTable(['#', '条件', '期間'], [
                [1, 'R1 テスト', '全体'], [2, 'R1 テスト', '前半'], [3, 'R1 テスト', '後半'],
                [4, 'R2 テスト', '全体'], [5, 'R2 テスト', '前半'], [6, 'R2 テスト', '後半'],
            ])
            ->assertSuccessful();

        $this->assertSame(0, BacktestRun::count());
    }

    public function test_データ取得中なら止める(): void
    {
        FetchRun::create(['status' => FetchRun::STATUS_RUNNING, 'heartbeat_at' => now()]);

        $this->artisan('backtest:run-all', ['--period' => ['2025-01-09:2025-01-16']])
            ->expectsOutputToContain('データ取得中、または実行中のバックテストがあるため、ここで止めます')
            ->assertSuccessful();

        $this->assertSame(0, BacktestRun::count());
    }

    public function test_指定の誤りはエラーにする(): void
    {
        $this->artisan('backtest:run-all', ['--period' => ['2025/01/09-2025/01/16']])->assertFailed();
        $this->artisan('backtest:run-all', ['--condition' => [9999]])->expectsOutputToContain('見つからない条件 ID があります：9999')->assertFailed();
    }
}

<?php

namespace Tests\Feature;

use App\Models\SimulationCondition;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SimulationConditionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * 売買ルールのシーダー
 */
class SimulationConditionSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_データファイルの1050件がすべて入力チェックを通って登録される(): void
    {
        $this->seed(SimulationConditionSeeder::class);

        $this->assertSame(1050, SimulationCondition::count());
        $this->assertSame(180, SimulationCondition::where('name', 'like', 'T1GC-%')->count());

        $c = SimulationCondition::where('name', 'T1GC-A08-B25-D05-T15')->sole();
        $this->assertSame([10_000_000, 10, 10_000, null], [$c->capital, $c->target_holdings, $c->price_max, $c->price_min]);
        $this->assertSame([
            ['period' => 8, 'min_rate' => '-100', 'weight' => '0'],
            ['period' => 25, 'min_rate' => '-100', 'weight' => '0'],
        ], $c->buy_mas);
        $this->assertSame([['x' => 8, 'y' => 25, 'days' => 5]], $c->buy_crosses);
        $this->assertSame([null, ['period' => 20, 'min_ratio' => null], 'volume_ratio'], [$c->buy_breakout, $c->buy_volume, $c->score_source]);
        $this->assertSame([false, false, false, true, '15', false, false], [
            $c->sell_rank_enabled, $c->sell_ma_change_enabled, $c->sell_cross_enabled,
            $c->sell_trailing_enabled, $c->sell_trailing_pct, $c->sell_time_enabled, $c->sell_bracket_enabled,
        ]);
    }

    public function test_高値更新80通りの条件(): void
    {
        $this->seed(SimulationConditionSeeder::class);

        $this->assertSame(80, SimulationCondition::where('name', 'like', 'T1HH-%')->count());
        $this->assertSame(40, SimulationCondition::where('name', 'like', 'T1HH-%-H2')->count());

        $ma = SimulationCondition::where('name', 'T1HH-N120-MA50-T10-H1')->sole();
        $this->assertSame([['period' => 50, 'min_rate' => '-100', 'weight' => '1']], $ma->buy_mas);
        $this->assertSame([['period' => 120, 'days' => 3], null, 'ma_rate', '10'], [$ma->buy_breakout, $ma->buy_volume, $ma->score_source, $ma->sell_trailing_pct]);

        $vol = SimulationCondition::where('name', 'T1HH-N060-VOL-T05-H2')->sole();
        $this->assertSame([['period' => 5, 'min_rate' => '-100', 'weight' => '0']], $vol->buy_mas);
        $this->assertSame([['period' => 60, 'days' => 3], ['period' => 20, 'min_ratio' => null], 'volume_ratio'], [$vol->buy_breakout, $vol->buy_volume, $vol->score_source]);

        $pattern = collect(SimulationConditionSeeder::patterns())->firstWhere('prefix', 'T1HH');
        $this->assertSame(['N', '点数の元', 'トレーリング率(%)', '期間'], $pattern['columns']);
        $this->assertSame([120, 'MA50の上昇率', 10, '前半'], collect($pattern['conditions'])->firstWhere('input.name', 'T1HH-N120-MA50-T10-H1')['params']);
    }

    public function test_型2押し目256回と型1回し直し6回の条件(): void
    {
        $this->seed(SimulationConditionSeeder::class);

        $this->assertSame(256, SimulationCondition::where('name', 'like', 'T2PB-%')->count());
        $this->assertSame(128, SimulationCondition::where('name', 'like', 'T2PB-%-H1')->count());
        $this->assertSame(6, SimulationCondition::where('name', 'like', 'T1GCH-%')->count());

        $tr = SimulationCondition::where('name', 'T2PB-P05-G030-TR08-H1')->sole();
        $this->assertSame([
            ['period' => 5, 'min_rate' => '-100', 'weight' => '0'],
            ['period' => 75, 'min_rate' => '0.3', 'weight' => '1'],
        ], $tr->buy_mas);
        $this->assertSame([['a' => 'price', 'b' => 75]], $tr->buy_relations);
        $this->assertSame([['x' => 'price', 'y' => 5, 'days' => 1]], $tr->buy_crosses);
        $this->assertSame(['ma_rate', true, '8', false, false], [$tr->score_source, $tr->sell_trailing_enabled, $tr->sell_trailing_pct, $tr->sell_time_enabled, $tr->sell_bracket_enabled]);

        $bracket = SimulationCondition::where('name', 'T2PB-X0515-G100-TP10SL03-H2')->sole();
        $this->assertSame([['x' => 5, 'y' => 15, 'days' => 1]], $bracket->buy_crosses);
        $this->assertSame([false, true, 10, true, '10', '3'], [
            $bracket->sell_trailing_enabled, $bracket->sell_time_enabled, $bracket->sell_time_days,
            $bracket->sell_bracket_enabled, $bracket->sell_take_profit_pct, $bracket->sell_stop_loss_pct,
        ]);

        $pattern = collect(SimulationConditionSeeder::patterns())->firstWhere('prefix', 'T2PB');
        $this->assertSame(['MA5がMA15を上抜け', '1', '利確・損切り', null, 10, 3, '後半'], collect($pattern['conditions'])->firstWhere('input.name', 'T2PB-X0515-G100-TP10SL03-H2')['params']);
    }

    public function test_型3本体360回と物差し30回の条件(): void
    {
        $this->seed(SimulationConditionSeeder::class);

        $this->assertSame(360, SimulationCondition::where('name', 'like', 'T3MR-%')->count());
        $this->assertSame(30, SimulationCondition::where('name', 'like', 'T3BS-%')->count());
        $p03 = SimulationCondition::where('name', 'T3BS-P03-R2-H1')->sole();
        $this->assertSame([3_000_000, 3, true, 6], [$p03->capital, $p03->target_holdings, $p03->sell_rank_enabled, $p03->sell_rank_n]);

        $c = SimulationCondition::where('name', 'T3MR-P05-L150-K15-R2-H1')->sole();
        $this->assertSame([5_000_000, 5], [$c->capital, $c->target_holdings]);
        $this->assertSame(['2.25', '1.5', '1.5', '1.5', '1.5'], array_column($c->buy_mas, 'min_rate'));
        $this->assertSame(['0', '0', '0', '0', '1'], array_column($c->buy_mas, 'weight'));
        $this->assertCount(5, $c->buy_relations);
        $this->assertSame([true, 10, false], [$c->sell_rank_enabled, $c->sell_rank_n, $c->sell_trailing_enabled]);

        $bs = SimulationCondition::where('name', 'T3BS-P10-TR10-H2')->sole();
        $this->assertSame([['period' => 75, 'min_rate' => '0', 'weight' => '1']], $bs->buy_mas);
        $this->assertSame([['a' => 'price', 'b' => 75]], $bs->buy_relations);
        $this->assertSame([false, true, '10'], [$bs->sell_rank_enabled, $bs->sell_trailing_enabled, $bs->sell_trailing_pct]);
    }

    public function test_型3くじ引き比較10回の条件(): void
    {
        $this->seed(SimulationConditionSeeder::class);

        $this->assertSame(10, SimulationCondition::where('name', 'like', 'T3VO-%')->count());
        $c = SimulationCondition::where('name', 'T3VO-P10-R2-H1')->sole();
        $this->assertSame([['period' => 75, 'min_rate' => '0', 'weight' => '0']], $c->buy_mas);
        $this->assertSame([['period' => 20, 'min_ratio' => null], 'volume_ratio', true, 20], [$c->buy_volume, $c->score_source, $c->sell_rank_enabled, $c->sell_rank_n]);
    }

    public function test_データファイルに結果CSVの組み合わせの列がある(): void
    {
        $pattern = collect(SimulationConditionSeeder::patterns())->firstWhere('prefix', 'T1GC');

        $this->assertSame(['MA_A', 'MA_B', 'クロスから日数', 'トレーリング率(%)'], $pattern['columns']);
        $this->assertSame('T1GC-A05-B15-D01-T05', $pattern['conditions'][0]['input']['name']);
        $this->assertSame(['MA5', 'MA15', 1, 5], $pattern['conditions'][0]['params']);
    }

    public function test_何度実行しても重複せず同じ名前は上書きしほかの条件には触れない(): void
    {
        $same = SimulationCondition::factory()->create(['name' => 'T1GC-A05-B15-D01-T05', 'target_holdings' => 3]);
        $other = SimulationCondition::factory()->create(['name' => 'R1 基準']); // 前のシーダーで入れた条件は消さない

        $this->seed(SimulationConditionSeeder::class);
        $this->seed(SimulationConditionSeeder::class);

        $this->assertSame(1051, SimulationCondition::count());
        $this->assertSame($same->id, SimulationCondition::where('name', 'T1GC-A05-B15-D01-T05')->value('id')); // 同じレコードを上書き
        $this->assertSame(10, $same->fresh()->target_holdings);
        $this->assertSame($other->updated_at->toIso8601String(), $other->fresh()->updated_at->toIso8601String());
    }

    public function test_入力エラーが1件でもあれば何も保存しない(): void
    {
        $seeder = new SimulationConditionSeeder;
        $seeder->conditions = [
            ['name' => '正しい条件'] + SimulationCondition::factory()->make()->toSnapshot(),
            ['name' => '上限超え'] + ['price_max' => 999_999] + SimulationCondition::factory()->make()->toSnapshot(),
        ];

        try {
            $seeder->run();
            $this->fail('例外が出るはず');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('条件「上限超え」に入力エラーがあるため、投入を中止しました', $e->getMessage());
            $this->assertStringContainsString('株価上限は', $e->getMessage());
        }

        $this->assertSame(0, SimulationCondition::count());
    }

    public function test_DatabaseSeederから呼ばれ何度実行しても見本ユーザーは1人(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(1050, SimulationCondition::count());
        $this->assertDatabaseCount('users', 1);
    }
}

<?php

namespace Tests\Feature;

use App\Models\BacktestRun;
use App\Models\FetchDate;
use App\Models\SimulationCondition;
use App\Models\Stock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 結果 CSV のコマンド（backtest:results-csv）
 */
class ResultsCsvCommandTest extends TestCase
{
    use RefreshDatabase;

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        $this->path = storage_path('framework/testing/results.csv');
        @unlink($this->path);
    }

    protected function tearDown(): void
    {
        @unlink($this->path);

        parent::tearDown();
    }

    /** 期間 01-06〜01-08 の完了した結果を 1 つ作る：10 万円で買い、01-07 に +3,000 円、01-08 に −1,000 円で売る */
    private function completedRun(SimulationCondition $condition, string $start = '2025-01-06', string $end = '2025-01-08'): BacktestRun
    {
        $run = BacktestRun::create([
            'simulation_condition_id' => $condition->id, 'condition_name' => $condition->name, 'condition_snapshot' => $condition->toSnapshot(),
            'start_date' => $start, 'end_date' => $end, 'status' => BacktestRun::STATUS_COMPLETED,
            'final_cumulative_pnl' => 2000, 'realized_pnl' => 2000, 'unrealized_pnl' => 0, 'trade_count' => 2, 'win_count' => 1, 'loss_count' => 1,
            'missed_buy_count' => 7, 'missed_buy_days' => 2,
        ]);
        foreach ([['2025-01-07', 3000, '2025-01-06'], ['2025-01-08', -1000, '2025-01-06']] as [$sellDate, $pnl, $buyDate]) {
            $buy = $run->trades()->create(['code' => '10010', 'side' => 'buy', 'decision_date' => $buyDate, 'execution_date' => $buyDate, 'timing' => 'open', 'price' => 1000, 'quantity' => 100]);
            $run->trades()->create([
                'code' => '10010', 'side' => 'sell', 'decision_date' => $sellDate, 'execution_date' => $sellDate, 'timing' => 'open',
                'price' => 1000 + $pnl / 100, 'quantity' => 100, 'pnl' => $pnl, 'buy_trade_id' => $buy->id,
                'reason' => ['groups' => [['group' => 'D', 'close' => '1', 'peak' => '1', 'line' => '1', 'pct' => '5']]],
            ]);
        }
        foreach (['2025-01-06' => 0, '2025-01-07' => 3000, '2025-01-08' => 2000] as $date => $cum) {
            $run->daily()->create(['date' => $date, 'realized_cum' => $cum, 'unrealized' => 0, 'cumulative_pnl' => $cum, 'daily_pnl' => 0, 'holding_count' => 0]);
        }

        return $run;
    }

    private function csv(): array
    {
        $text = file_get_contents($this->path);
        $this->assertStringStartsWith("\xEF\xBB\xBF", $text); // Excel 用の BOM

        return array_map('str_getcsv', explode("\n", trim(substr($text, 3))));
    }

    public function test_記録表と同じ列で条件ごとに1行出し組み合わせの列はデータファイルから取る(): void
    {
        foreach (['2025-01-06', '2025-01-07', '2025-01-08'] as $date) {
            FetchDate::create(['date' => $date, 'status' => FetchDate::STATUS_DONE]);
        }
        Stock::create(['code' => '10010', 'name' => 'サンプル', 'market_code' => '0111', 'is_common_stock' => true]);
        foreach (['2025-01-06' => 100, '2025-01-08' => 110] as $date => $close) {
            DB::table('daily_quotes')->insert(['code' => '10010', 'date' => $date, 'adj_close' => $close]);
        }

        $first = SimulationCondition::factory()->create(['name' => 'T1GC-A05-B15-D01-T05']);
        $run = $this->completedRun($first);
        $this->completedRun($first, '2025-01-06', '2025-01-07'); // 別の期間の結果は使わない
        SimulationCondition::factory()->create(['name' => 'T1GC-A05-B15-D01-T08']); // まだ結果がない
        SimulationCondition::factory()->create(['name' => 'R1 基準']);               // 接頭辞が違う

        $this->artisan('backtest:results-csv', ['--prefix' => 'T1GC', '--period' => ['2025-01-06:2025-01-08'], '--output' => $this->path])
            ->expectsOutputToContain('2 条件を書き出しました')
            ->expectsOutputToContain('1 条件は、この期間の完了した結果がない')
            ->assertSuccessful();

        [$header, $row1, $row2] = $this->csv();
        $this->assertSame([
            'No', '条件名', 'MA_A', 'MA_B', 'クロスから日数', 'トレーリング率(%)', '結果ID', '対象', '累積損益(円)', '使ったお金(円)', '利回り(%)',
            'プライム平均との差(%)', '上位5回除外の損益(円)', '取引回数', '勝率(%)', '平均利益(円)', '平均損失(円)', '平均勝ち÷平均負け', 'PF',
            '最大ドローダウン(円)', '勝ちの平均保有日数', '負けの平均保有日数', '最大連敗数', '枠がいっぱいで買えなかった件数',
            '対象の平均(%)', '対象の平均との差(%)', '対象の平均・株価範囲(%)', '対象の平均・株価範囲との差(%)',
            '営業日数', '月あたり利回り(%)', '対象の平均との差・月あたり(%)',
            '台地の判定', '候補', '前半の利回り(%)', '後半の利回り(%)', 'メモ',
        ], $header);

        // 使ったお金：01-06 に 10 万円 × 2 → 20 万円。利回り 2000 ÷ 200000 ＝ 1%。プライム平均 +10% → 差 −9%
        // 上位 5 回の勝ち（+3,000）を除く → −1,000。平均勝ち÷平均負け ＝ 3000 ÷ 1000。ドローダウン 3,000 → 2,000
        $this->assertSame([
            '1', 'T1GC-A05-B15-D01-T05', 'MA5', 'MA15', '1', '5', (string) $run->id, '', '2000', '200000', '1.00', '-9.00', '-1000',
            '2', '50.0', '3000', '-1000', '3.00', '3.00', '-1000', '1.0', '2.0', '1', '7',
            // 対象の平均（ここでは対象もプライムの同じ銘柄）+10% → 差 −9%。株価の範囲（〜条件の上限）にも入る
            '10.00', '-9.00', '10.00', '-9.00',
            // 01-06〜01-08 の 3 営業日：利回り 1% → 月あたり 1 × 20 ÷ 3 ＝ 6.67%、差 −9% → −60%
            '3', '6.67', '-60.00', '', '', '', '', '',
        ], $row1);
        $this->assertSame(['2', 'T1GC-A05-B15-D01-T08', 'MA5', 'MA15', '1', '8', ''], array_slice($row2, 0, 7));
        $this->assertCount(36, $row2);
    }

    public function test_期間を複数指定すると条件ごとにそのどれかの結果を使う(): void
    {
        $first = SimulationCondition::factory()->create(['name' => 'T1HH-N120-MA50-T10-H1']);
        $second = SimulationCondition::factory()->create(['name' => 'T1HH-N120-MA50-T10-H2']);
        $runFirst = $this->completedRun($first, '2025-01-06', '2025-01-07');
        $runSecond = $this->completedRun($second, '2025-01-07', '2025-01-08');

        $this->artisan('backtest:results-csv', [
            '--prefix' => 'T1HH', '--period' => ['2025-01-06:2025-01-07', '2025-01-07:2025-01-08'], '--output' => $this->path,
        ])->expectsOutputToContain('2 条件を書き出しました')->assertSuccessful();

        [, $row1, $row2] = $this->csv();
        // 組み合わせの列（N、点数の元、トレーリング率、期間）はデータファイルから
        $this->assertSame(['1', 'T1HH-N120-MA50-T10-H1', '120', 'MA50の上昇率', '10', '前半', (string) $runFirst->id], array_slice($row1, 0, 7));
        $this->assertSame(['2', 'T1HH-N120-MA50-T10-H2', '120', 'MA50の上昇率', '10', '後半', (string) $runSecond->id], array_slice($row2, 0, 7));
    }

    public function test_接頭辞の条件がなければ失敗する(): void
    {
        $this->artisan('backtest:results-csv', ['--prefix' => 'NONE', '--output' => $this->path])
            ->expectsOutputToContain('名前が「NONE」で始まる条件がありません')
            ->assertFailed();
    }
}

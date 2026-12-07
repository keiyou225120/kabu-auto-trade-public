<?php

namespace Tests\Feature;

use App\Domain\Backtest\BacktestCondition;
use App\Domain\Backtest\BacktestEngine;
use App\Models\BacktestRun;
use App\Models\FetchDate;
use App\Models\SimulationCondition;
use App\Models\Stock;
use App\Services\Backtest\BacktestPreflight;
use App\Services\Backtest\DailyView;
use App\Services\Backtest\DatabasePriceSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 結果詳細の「日ごとの様子」（DailyView）。バックテスト本番の判定と食い違わないことを、全部の日で確かめる
 */
class DailyViewTest extends TestCase
{
    use RefreshDatabase;

    private SimulationCondition $condition;

    /** @var list<string> */
    private array $days = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config(['services.jquants.fake' => true]);

        // 8 銘柄 × 40 営業日。上げ下げを混ぜて、買い・売り・買い直し・保有中・枠いっぱい・株価の上限超えが起きるようにする
        $codes = ['10010', '10020', '10030', '10040', '10050', '10060', '10070', '10080'];
        foreach ($codes as $i => $code) {
            Stock::create(['code' => $code, 'name' => "銘柄{$i}", 'market_code' => '0111', 'is_common_stock' => true]);
        }
        $date = new \DateTimeImmutable('2025-01-06');
        for ($day = 0; $day < 40; $day++) {
            while (in_array($date->format('N'), ['6', '7'], true)) {
                $date = $date->modify('+1 day');
            }
            $d = $date->format('Y-m-d');
            $this->days[] = $d;
            FetchDate::create(['date' => $d, 'status' => FetchDate::STATUS_DONE]);
            foreach ($codes as $i => $code) {
                // 10080 は株価上限（3,000 円）より高い
                $base = $code === '10080' ? 5000 : 1000 + 100 * $i;
                $close = $base * (1 + 0.004 * $day * (($i % 3) - 0.5)) + 40 * sin($day * (0.7 + 0.2 * $i)) + 15 * cos($day * 1.3 + $i);
                $close = round($close, 1);
                DB::table('daily_quotes')->insert([
                    'code' => $code, 'date' => $d,
                    'open' => $close - 3, 'high' => $close + 10, 'low' => $close - 10, 'close' => $close, 'volume' => 1000 + 37 * (($day * 7 + $i) % 11),
                    'adj_open' => $close - 3, 'adj_high' => $close + 10, 'adj_low' => $close - 10, 'adj_close' => $close, 'adj_volume' => 1000 + 37 * (($day * 7 + $i) % 11),
                ]);
            }
            $date = $date->modify('+1 day');
        }

        $this->condition = SimulationCondition::defaults();
        $this->condition->fill([
            'name' => '日ごとのテスト',
            'capital' => 900_000, 'target_holdings' => 3, 'price_max' => 3_000,
            'buy_mas' => [['period' => 1, 'min_rate' => '-100', 'weight' => '0'], ['period' => 3, 'min_rate' => '-0.5', 'weight' => '1']],
            'buy_relations' => [['a' => 'price', 'b' => 3]],
            'sell_rank_enabled' => false,
            'sell_trailing_enabled' => true, 'sell_trailing_pct' => '2',
        ])->save();
    }

    private function runBacktest(): BacktestRun
    {
        $this->post('/backtests', ['condition_id' => $this->condition->id, 'start_date' => $this->days[5], 'end_date' => $this->days[39], 'target_type' => 'markets', 'markets' => ['0111']])->assertSessionHasNoErrors();

        return BacktestRun::sole();
    }

    /** バックテスト本番と同じ入力でエンジンを動かし、判断日ごとの候補（順位・買ったか・買わなかった理由）を取る */
    private function engineCandidates(BacktestRun $run): array
    {
        $condition = BacktestCondition::fromSnapshot($run->condition_snapshot);
        $universe = \App\Services\Backtest\BacktestTarget::codes($run->target);
        $found = [];
        app(BacktestEngine::class)->run(
            $condition, new DatabasePriceSource($universe), app(BacktestPreflight::class)->tradingDays($condition, $run->start_date, $run->end_date),
            $run->start_date, $run->end_date, $universe, [], $run->end_date, null,
            function (string $date, array $candidates) use (&$found) {
                $found[$date] = array_column($candidates, null, 'code');
            },
        );

        return $found;
    }

    public function test_全部の日で順位と判定がバックテスト本番と一致する(): void
    {
        $run = $this->runBacktest();
        $engine = $this->engineCandidates($run);
        $view = app(DailyView::class);
        $labels = [
            BacktestEngine::SKIP_HELD => '保有中',
            BacktestEngine::SKIP_PRICE_OVER => '見送り：株価が上限より上',
            BacktestEngine::SKIP_NO_SLOT => '見送り：枠がいっぱい',
        ];
        $seen = [];

        $dates = $run->daily()->orderBy('date')->pluck('date')->all();
        foreach (array_slice($dates, 1) as $i => $date) {
            $decision = $dates[$i];
            $day = $view->forDate($run, $date, true);
            $this->assertSame($decision, $day['decision_date']);
            $this->assertSame(count($engine[$decision] ?? []), $day['passed_count'], $date);

            foreach ($day['rows'] as $row) {
                $expected = $engine[$decision][$row['code']] ?? null;
                $seen = [...$seen, ...array_column($row['moves'], 'label')];
                $this->assertSame($expected['rank'] ?? null, $row['rank'], "{$date} {$row['code']}");
                if ($expected === null) {
                    $this->assertTrue($row['held'] || $row['moves'] !== [], "{$date} {$row['code']}：圏外の行は保有中か約定のある銘柄だけ");

                    continue;
                }
                $kinds = array_column($row['moves'], 'label');
                if ($expected['decision'] === 'buy') {
                    $this->assertContains('買った', $kinds, "{$date} {$row['code']}");
                } else {
                    $this->assertContains($labels[$expected['skip_reason']], $kinds, "{$date} {$row['code']}");
                }
            }
        }

        // このデータで、確かめたい種類がひととおり出ていること
        foreach (['買った', '売った', '保有中', '見送り：枠がいっぱい', '見送り：株価が上限より上'] as $label) {
            $this->assertContains($label, $seen, $label);
        }
    }

    public function test_保有中で圏外の銘柄を先頭にまとめ売った銘柄と損益の増減を出す(): void
    {
        $run = $this->runBacktest();
        $view = app(DailyView::class);
        $foundOut = false;
        foreach ($run->daily()->orderBy('date')->pluck('date')->slice(1) as $date) {
            $rows = $view->forDate($run, $date, true)['rows'];
            $groups = array_map(fn ($r) => $r['rank'] === null && $r['held'] ? 0 : 1, $rows);
            $sorted = $groups;
            sort($sorted);
            $this->assertSame($sorted, $groups, $date); // 圏外の保有が先
            $foundOut = $foundOut || in_array(0, $groups, true);
        }
        $this->assertTrue($foundOut, '圏外の保有銘柄が出る日がある');

        // 売りのある日：確定損益の増減 ＝ その日に売った取引の損益の合計
        $sellDate = $run->trades()->where('side', 'sell')->value('execution_date');
        $day = $view->forDate($run, $sellDate);
        $sold = collect($day['rows'])->flatMap(fn ($r) => $r['moves'])->where('kind', 'sell')->sum(fn ($m) => (float) $m['pnl']);
        $this->assertEqualsWithDelta((float) $day['realized_change'], $sold, 0.01);
    }

    public function test_画面の断片を返し開始日は前の判断がない(): void
    {
        $run = $this->runBacktest();

        $this->get("/backtests/{$run->id}")->assertOk()->assertSee('data-day-container', false)->assertDontSee('保有中の銘柄（終了時点）');
        $this->get("/backtests/{$run->id}/days/{$this->days[20]}")->assertOk()
            ->assertSee(substr($this->days[20], 0, 4).'/'.substr($this->days[20], 5, 2).'/'.substr($this->days[20], 8, 2).' の約定')
            ->assertSee('前営業日');
        $this->get("/backtests/{$run->id}/days/{$run->start_date}")->assertOk()->assertSee('この日は開始日なので、前営業日の判断はありません。');
        // 期間より後の日は最終日に寄せる
        $this->get("/backtests/{$run->id}/days/2030-01-01")->assertOk()->assertSee(str_replace('-', '/', $run->end_date).' の約定');
        $this->get("/backtests/{$run->id}/days/bad")->assertNotFound();
    }
}

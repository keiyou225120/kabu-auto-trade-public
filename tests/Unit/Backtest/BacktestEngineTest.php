<?php

namespace Tests\Unit\Backtest;

use App\Domain\Backtest\BacktestCancelledException;
use App\Domain\Backtest\BacktestCondition;
use App\Domain\Backtest\BacktestEngine;
use App\Domain\Backtest\BacktestResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ArrayPriceSource;

/**
 * バックテストの日次処理（docs/03 §3〜4、§8 のテスト観点）。
 *
 * 価格は「終値だけ」を並べ、始値は 終値 − 0.5 とする（ArrayPriceSource）。
 * 買い条件は MA2 の上昇率 ≥ 0 の 1 本だけ。MA2 の上昇率は 3 本目の終値から出せるので、
 * 1〜2 日目を遡り期間、3 日目（d3）を開始日にする。
 */
class BacktestEngineTest extends TestCase
{
    private const DAYS = ['2025-01-01', '2025-01-02', '2025-01-03', '2025-01-06', '2025-01-07', '2025-01-08', '2025-01-09', '2025-01-10'];

    private function condition(array $overrides = []): BacktestCondition
    {
        return BacktestCondition::fromSnapshot(array_replace([
            'capital' => 100_000, 'target_holdings' => 1, 'buy_timing' => 'open', 'sell_timing' => 'open',
            'buy_mas' => [['period' => 2, 'min_rate' => '0', 'weight' => '1']], 'buy_relations' => [],
            'price_max' => 1000, 'price_min' => null,
            'sell_rank_enabled' => true, 'sell_rank_n' => 1,
        ], $overrides));
    }

    private function backtest(BacktestCondition $condition, array $series, ?array $universe = null, string $end = '2025-01-10', ?callable $onProgress = null): BacktestResult
    {
        $source = new ArrayPriceSource(self::DAYS, $series);

        return (new BacktestEngine)->run(
            $condition, $source, self::DAYS, '2025-01-03', $end,
            $universe ?? array_map('strval', array_keys($series)),
            $source->lastDataDates(), $source->latestDataDate(), $onProgress,
        );
    }

    /** @return list<string> イベントを「日付 区分 銘柄 価格」の文字列で並べる */
    private function events(BacktestResult $result): array
    {
        return array_map(
            fn ($t) => trim("{$t['execution_date']} {$t['side']} {$t['code']} ".($t['price'] === null ? '' : rtrim(rtrim($t['price'], '0'), '.'))),
            $result->trades,
        );
    }

    private function dailyOn(BacktestResult $result, string $date): array
    {
        return array_values(array_filter($result->daily, fn ($d) => $d['date'] === $date))[0];
    }

    /** 上昇 → d07 に下落して圏外 → d08 に売り、の値動き */
    private const RISE_THEN_FALL = [100, 101, 102, 103, 99, 98, 98, 98];

    public static function timings(): array
    {
        return [
            '買い始値・売り始値' => ['open', 'open', '102.5', '97.5'],
            '買い始値・売り終値' => ['open', 'close', '102.5', '98'],
            '買い終値・売り始値' => ['close', 'open', '103', '97.5'],
            '買い終値・売り終値' => ['close', 'close', '103', '98'],
        ];
    }

    #[DataProvider('timings')]
    public function test_約定タイミング4通りで判断日の翌営業日に約定する(string $buyTiming, string $sellTiming, string $buyPrice, string $sellPrice): void
    {
        $result = $this->backtest($this->condition(['buy_timing' => $buyTiming, 'sell_timing' => $sellTiming]), ['10000' => self::RISE_THEN_FALL]);

        [$buy, $sell] = $result->trades;
        // 判断は d3 の終値（102）で行い、約定は翌営業日 d4（01-06）。先読みしていない
        $this->assertSame(['buy', '2025-01-03', '2025-01-06', $buyTiming], [$buy['side'], $buy['decision_date'], $buy['execution_date'], $buy['timing']]);
        $this->assertSame(0, bccomp($buyPrice, $buy['price'], 6));
        // 株数 ＝ 100 × floor(100,000 ÷ (102 × 100)) ＝ 900（判断日の終値で計算し、約定価格では変えない）
        $this->assertSame(900, $buy['quantity']);

        // d5（01-07）に MA2 が下がって圏外 → d6（01-08）に売る
        $this->assertSame(['sell', '2025-01-07', '2025-01-08'], [$sell['side'], $sell['decision_date'], $sell['execution_date']]);
        $this->assertSame(0, bccomp($sellPrice, $sell['price'], 6));
        $this->assertSame(0, bccomp(bcmul(bcsub($sellPrice, $buyPrice, 6), '900', 6), $sell['pnl'], 6));
        $this->assertSame([['group' => 'A', 'rank' => null, 'keep' => 1]], $sell['reason']['groups']);
        $this->assertSame(['rank' => 1, 'score' => '0.99', 'rates' => [2 => '0.995']], $buy['reason']);
    }

    public function test_累積損益は確定と評価の合計で二重計上しない(): void
    {
        $result = $this->backtest($this->condition(['sell_timing' => 'close']), ['10000' => self::RISE_THEN_FALL]);

        // d3：まだ保有なし
        $this->assertSame(0, bccomp('0', $this->dailyOn($result, '2025-01-03')['cumulative_pnl'], 6));
        // d4：始値 102.5 で 900 株買い、終値 103 で評価 → +450
        $d4 = $this->dailyOn($result, '2025-01-06');
        $this->assertSame(0, bccomp('450', $d4['unrealized'], 6));
        $this->assertSame(1, $d4['holding_count']);
        // d5：終値 99 → 評価 −3,150、日次 −3,600
        $d5 = $this->dailyOn($result, '2025-01-07');
        $this->assertSame(0, bccomp('-3150', $d5['cumulative_pnl'], 6));
        $this->assertSame(0, bccomp('-3600', $d5['daily_pnl'], 6));
        // d6：終値 98 で売却 → 確定 −4,050、評価 0（売った分は評価から外れる）
        $d6 = $this->dailyOn($result, '2025-01-08');
        $this->assertSame(0, bccomp('-4050', $d6['realized_cum'], 6));
        $this->assertSame(0, bccomp('0', $d6['unrealized'], 6));
        $this->assertSame(0, $d6['holding_count']);
        // その後も確定損益は残る
        $this->assertSame(0, bccomp('-4050', $this->dailyOn($result, '2025-01-10')['cumulative_pnl'], 6));

        $this->assertSame(1, $result->summary['trade_count']);
        $this->assertSame(0, $result->summary['win_count']);
        $this->assertSame(1, $result->summary['loss_count']);
    }

    public function test_同じ日に売ってから買い売った銘柄を買い直せる(): void
    {
        // 売り B：MA2 の変化率 ≤ 1000%（常に成立）。買いは毎日 1 位になるので、売った銘柄を同じ日に買い直す
        $condition = $this->condition([
            'sell_rank_enabled' => false,
            'sell_ma_change_enabled' => true, 'sell_ma_changes' => [['period' => 2, 'threshold' => '1000']],
        ]);
        $result = $this->backtest($condition, ['10000' => [100, 101, 102, 103, 104, 105, 106, 107]], end: '2025-01-08');

        $this->assertSame([
            '2025-01-06 buy 10000 102.5',
            '2025-01-07 sell 10000 103.5', // 売り → 買いの順
            '2025-01-07 buy 10000 103.5',
            '2025-01-08 sell 10000 104.5',
            '2025-01-08 buy 10000 104.5',
        ], $this->events($result));
    }

    public function test_始値で買い終値で売る日は始値の買いが先(): void
    {
        $condition = $this->condition([
            'buy_timing' => 'open', 'sell_timing' => 'close', 'target_holdings' => 1,
            'sell_rank_enabled' => false,
            'sell_ma_change_enabled' => true, 'sell_ma_changes' => [['period' => 2, 'threshold' => '1000']],
        ]);
        $result = $this->backtest($condition, ['10000' => [100, 101, 102, 103, 104, 105, 106, 107]], end: '2025-01-07');

        // d5（01-07）：始値で買い（d4 判断）→ 終値で売り（d4 判断）
        $this->assertSame(['2025-01-06 buy 10000 102.5', '2025-01-07 buy 10000 103.5', '2025-01-07 sell 10000 104'], $this->events($result));
    }

    public function test_株価上限ちょうどなら買い超えたら飛ばして次の順位を買う(): void
    {
        $series = [
            '10000' => [100, 101, 102, 104, 106, 108, 110, 112], // 上昇率が大きい（1 位）
            '20000' => [50, 50.2, 50.4, 50.6, 50.8, 51, 51.2, 51.4],
        ];

        $atMax = $this->backtest($this->condition(['price_max' => 102]), $series, end: '2025-01-06');
        $this->assertSame('10000', $atMax->trades[0]['code']); // 終値 102 ＝ 上限 → 買える

        $overMax = $this->backtest($this->condition(['price_max' => 101]), $series, end: '2025-01-06');
        $this->assertSame('20000', $overMax->trades[0]['code']); // 1 位は上限超えで飛ばし、2 位を買う
        // 株数 ＝ 100 × floor(100,000 ÷ (50.4 × 100)) ＝ 1,900
        $this->assertSame(1900, $overMax->trades[0]['quantity']);

        $underMin = $this->backtest($this->condition(['price_min' => 60]), $series, end: '2025-01-06');
        $this->assertSame('10000', $underMin->trades[0]['code']);
        $this->assertSame([], $this->backtest($this->condition(['price_min' => 103]), $series, end: '2025-01-06')->trades);
    }

    public function test_候補が足りなくても条件を緩めず枠を空ける(): void
    {
        $result = $this->backtest($this->condition(['target_holdings' => 3, 'capital' => 300_000]), [
            '10000' => [100, 101, 102, 103, 104, 105, 106, 107],
            '20000' => [100, 99, 98, 97, 96, 95, 94, 93], // 下落中で通過しない
        ], end: '2025-01-06');

        $this->assertSame(['2025-01-06 buy 10000 102.5'], $this->events($result));
    }

    public function test_対象銘柄の外は買わない(): void
    {
        $result = $this->backtest($this->condition(), [
            '10000' => [100, 101, 102, 103, 104, 105, 106, 107],
            '13060' => [100, 110, 120, 130, 140, 150, 160, 170], // ETF など対象外（上昇率は大きい）
        ], universe: ['10000'], end: '2025-01-06');

        $this->assertSame(['2025-01-06 buy 10000 102.5'], $this->events($result));
    }

    public function test_約定日に価格がなければ買いは見送り売りも見送って保有を続ける(): void
    {
        // 買い：d4 にデータなし → 見送り。d4 も判断できないので、d5 判断（データあり）で d6 に買う
        $buySkipped = $this->backtest($this->condition(), ['10000' => [100, 101, 102, null, 104, 105, 106, 107]], end: '2025-01-08');
        $this->assertSame(['2025-01-06 buy_skipped 10000', '2025-01-08 buy 10000 104.5'], $this->events($buySkipped));

        // 売り：d6（01-08）に始値がない（売買停止）→ 見送り。保有は続き、直近の終値で評価する
        $result = $this->backtest($this->condition(), ['10000' => [100, 101, 102, 103, 99, [null, null], 97, 96]]);
        $this->assertSame([
            '2025-01-06 buy 10000 102.5',
            '2025-01-08 sell_skipped 10000',
            // d6 は判断日データがないので判定しない（暫定 T9）。d7 に改めて判定して圏外 → d8 に売る
            '2025-01-10 sell 10000 95.5',
        ], $this->events($result));
        $d6 = $this->dailyOn($result, '2025-01-08');
        $this->assertSame(1, $d6['holding_count']);
        $this->assertSame(0, bccomp(bcmul(bcsub('99', '102.5', 6), '900', 6), $d6['unrealized'], 6)); // 直近の終値 99 で評価（暫定 T7）
    }

    public function test_売りが見送りになっても同じ判断日の買いは実行し保有数が目標を超えることがある(): void
    {
        $condition = $this->condition([
            'sell_rank_enabled' => false,
            'sell_ma_change_enabled' => true, 'sell_ma_changes' => [['period' => 2, 'threshold' => '1000']],
        ]);
        $result = $this->backtest($condition, [
            '10000' => [100, 101, 102, 103, [null, 104], 105, 106, 107], // d5（01-07）の始値がない
            '20000' => [100, 100, 99, 105, 110, 111, 112, 113],          // d4 で 1 位になる
        ], end: '2025-01-07');

        $this->assertSame(['2025-01-06 buy 10000 102.5', '2025-01-07 sell_skipped 10000', '2025-01-07 buy 20000 109.5'], $this->events($result));
        $this->assertSame(2, $this->dailyOn($result, '2025-01-07')['holding_count']); // 目標 1 を一時的に超える
    }

    public function test_データが途絶えた保有銘柄は最終データ日の終値で上場廃止決済する(): void
    {
        $result = $this->backtest($this->condition(['sell_rank_n' => 5]), [
            '10000' => [100, 101, 102, 103, 104, null, null, null],    // 01-07 が最終データ日
            '20000' => [100, 100, 100, 100, 100, 100, 100, 100],       // データ全体の最新日は 01-10
        ]);

        $delist = $result->trades[1];
        $this->assertSame(['delist', '2025-01-07', '104'], [$delist['side'], $delist['execution_date'], rtrim(rtrim($delist['price'], '0'), '.')]);
        $this->assertSame(0, $result->trades[1]['buy_trade']);
        $this->assertSame(0, bccomp(bcmul(bcsub('104', '102.5', 6), '900', 6), $result->summary['realized_pnl'], 6));
    }

    public function test_終了日は判断せず保有は終値で評価して残す(): void
    {
        $result = $this->backtest($this->condition(['sell_rank_n' => 5]), ['10000' => [100, 101, 102, 103, 104, 105, 106, 107]]);

        $this->assertCount(1, $result->trades); // 終了日 01-10 の判断で新しい注文は作らない
        $this->assertSame('2025-01-10', $result->daily[array_key_last($result->daily)]['date']);
        $this->assertSame(0, bccomp(bcmul(bcsub('107', '102.5', 6), '900', 6), $result->summary['unrealized_pnl'], 6));
        $this->assertSame(0, bccomp('107', $result->holdings[0]['last_close'], 6));
        $this->assertSame(0, $result->summary['trade_count']);
    }

    public function test_中止を求められたら日の区切りで止まる(): void
    {
        $calls = [];
        $this->expectException(BacktestCancelledException::class);

        try {
            $this->backtest($this->condition(), ['10000' => self::RISE_THEN_FALL], onProgress: function (int $done, int $total) use (&$calls) {
                $calls[] = "{$done}/{$total}";

                return $done < 2;
            });
        } finally {
            $this->assertSame(['1/6', '2/6'], $calls);
        }
    }

    public function test_判断日ごとに通過銘柄と買わなかった理由を渡し結果は変わらない(): void
    {
        $series = [
            '10000' => [100, 101, 102, 104, 106, 108, 110, 112], // 上昇率が大きい（1 位）
            '20000' => [50, 50.2, 50.4, 50.6, 50.8, 51, 51.2, 51.4],
            '30000' => [2000, 2010, 2020, 2030, 2040, 2050, 2060, 2070], // 株価上限超え
        ];
        $condition = $this->condition(['sell_rank_n' => 5]);
        $source = new ArrayPriceSource(self::DAYS, $series);
        $args = [$condition, $source, self::DAYS, '2025-01-03', '2025-01-07', ['10000', '20000', '30000'], $source->lastDataDates(), $source->latestDataDate()];

        $seen = [];
        $traced = (new BacktestEngine)->run(...$args, onCandidates: function (string $date, array $candidates) use (&$seen) {
            $seen[$date] = array_map(fn ($c) => [$c['code'], $c['rank'], $c['decision'], $c['skip_reason']], $candidates);
        });
        $plain = (new BacktestEngine)->run(...$args);

        // 受け取り口を使っても、売買と損益は同じ
        $this->assertEquals($plain->trades, $traced->trades);
        $this->assertEquals($plain->daily, $traced->daily);

        // 01-03：枠 1 に 1 位を買い、残りは理由付きで「買わず」
        $this->assertSame([
            ['10000', 1, 'buy', null],
            ['30000', 2, 'skip', BacktestEngine::SKIP_PRICE_OVER], // 株価上限超えを、空き枠なしより先に理由にする
            ['20000', 3, 'skip', BacktestEngine::SKIP_NO_SLOT],
        ], $seen['2025-01-03']);
        // 01-06：1 位は保有中（空き枠 0 でも「保有中」を理由にする）
        $this->assertSame(BacktestEngine::SKIP_HELD, $seen['2025-01-06'][0][3]);
        // 終了日（01-07）は判断しないので渡さない
        $this->assertArrayNotHasKey('2025-01-07', $seen);
    }

    public function test_抜け条件を満たした日だけ買う(): void
    {
        // 株価が MA2 を d4（01-06）に上に抜ける。○＝1 なので d3 では買わず、d4 を判断日として翌日 d5 に買う
        $condition = $this->condition([
            'buy_mas' => [['period' => 2, 'min_rate' => '-100', 'weight' => '1']],
            'buy_crosses' => [['x' => 'price', 'y' => 2, 'days' => 1]],
        ]);
        $result = $this->backtest($condition, ['10000' => [100, 100, 100, 104, 105, 106, 107, 108]]);

        $this->assertSame(['2025-01-06', '2025-01-07'], [$result->trades[0]['decision_date'], $result->trades[0]['execution_date']]);
    }

    /** 売り F だけを使う条件（損切り 5%、利確は指定があれば） */
    private function bracketCondition(array $overrides = []): BacktestCondition
    {
        return $this->condition($overrides + [
            'sell_rank_enabled' => false,
            'sell_bracket_enabled' => true, 'sell_take_profit_pct' => null, 'sell_stop_loss_pct' => '5',
        ]);
    }

    public function test_fは寄付で買った当日から安値で損切りする(): void
    {
        // d4 の寄付 103 で買い、同じ日の安値 90 が線 97.85 に届く → その日のうちに 97.85 で売れた
        $result = $this->backtest($this->bracketCondition(), ['10000' => [100, 101, 102, [103, 104, 105, 90], 105, 106, 107, 108]]);

        $this->assertSame(['2025-01-06 buy 10000 103', '2025-01-06 sell 10000 97.85'], array_slice($this->events($result), 0, 2));
        $sell = $result->trades[1];
        $this->assertSame(['2025-01-06', 'intraday'], [$sell['decision_date'], $sell['timing']]);
        $this->assertSame(['group' => 'F', 'kind' => 'stop', 'line' => '97.8500', 'gap' => false], $sell['reason']['groups'][0]);
    }

    public function test_fは同じ日に利確と損切りの両方に届いたら損切り(): void
    {
        $condition = $this->bracketCondition(['sell_take_profit_pct' => '10']);
        $result = $this->backtest($condition, ['10000' => [100, 101, 102, [103, 104, 120, 90], 105, 106, 107, 108]]);

        $this->assertSame('2025-01-06 sell 10000 97.85', $this->events($result)[1]);
    }

    public function test_fは寄付で線を越えていたら寄付で売る(): void
    {
        $result = $this->backtest($this->bracketCondition(), ['10000' => [100, 101, 102, [103, 104], [95, 96, 97, 94], 106, 107, 108]]);

        $this->assertSame('2025-01-07 sell 10000 95', $this->events($result)[1]);
        $this->assertTrue($result->trades[1]['reason']['groups'][0]['gap']);
    }

    public function test_fは終値で買った日は判定せず翌日から(): void
    {
        // d4 の終値 104 で買う。d4 の安値 90 では売らず、d5 の安値 98 は線 98.8 に届くので売る
        $result = $this->backtest($this->bracketCondition(['buy_timing' => 'close']), ['10000' => [100, 101, 102, [103, 104, 105, 90], [104, 105, 106, 98], 106, 107, 108]]);

        $this->assertSame(['2025-01-06 buy 10000 104', '2025-01-07 sell 10000 98.8'], array_slice($this->events($result), 0, 2));
    }

    public function test_fで売れたら引けの売り注文は取り消す(): void
    {
        // E（1 営業日）で d5 に売りを決め、d6 の引けで売る予定。d6 の日中に損切りの線に届くので、F で先に売れる
        $condition = $this->bracketCondition(['sell_timing' => 'close', 'sell_time_enabled' => true, 'sell_time_days' => 1]);
        $result = $this->backtest($condition, ['10000' => [100, 101, 102, [103, 104], [104, 105], [105, 106, 107, 90], 107, 108]]);

        $sells = array_values(array_filter($result->trades, fn ($t) => $t['side'] === 'sell' && $t['buy_trade'] === 0));
        $this->assertCount(1, $sells);
        $this->assertSame(['2025-01-08', 'intraday', 'F'], [$sells[0]['execution_date'], $sells[0]['timing'], $sells[0]['reason']['groups'][0]['group']]);
        $this->assertSame(0, bccomp('97.85', $sells[0]['price'], 6));
    }

    public function test_dは買った後の終値の最高値から下がったら翌日に売る(): void
    {
        // d4 の寄付 103 で買い、終値 110 → d5 終値 120（最高値）→ d6 終値 107 ≤ 線 108 → d7 の寄付 100.5 で売る
        $condition = $this->condition(['sell_rank_enabled' => false, 'sell_trailing_enabled' => true, 'sell_trailing_pct' => '10']);
        $result = $this->backtest($condition, ['10000' => [100, 101, 102, [103, 110], 120, 107, 101, 102]]);

        $this->assertSame(['2025-01-06 buy 10000 103', '2025-01-09 sell 10000 100.5'], array_slice($this->events($result), 0, 2));
        $this->assertSame(['group' => 'D', 'close' => '107', 'peak' => '120', 'line' => '108.0000', 'pct' => '10'], $result->trades[1]['reason']['groups'][0]);
    }

    public function test_eは買った日を0日目として数えn日目の翌日に売る(): void
    {
        // d4 に買い（0 日目）→ d5 が 1 日目、d6 が 2 日目で成立 → d7 の寄付で売る
        $condition = $this->condition(['sell_rank_enabled' => false, 'sell_time_enabled' => true, 'sell_time_days' => 2]);
        $result = $this->backtest($condition, ['10000' => [100, 101, 102, 103, 104, 105, 106, 107]]);

        $this->assertSame(['2025-01-06 buy 10000 102.5', '2025-01-09 sell 10000 105.5'], array_slice($this->events($result), 0, 2));
        $this->assertSame(['group' => 'E', 'days' => 2, 'limit' => 2], $result->trades[1]['reason']['groups'][0]);
    }

    public function test_枠がいっぱいで買えなかった件数と日数を数える(): void
    {
        // 枠は 1 つ。上昇率の高い 20000 を持ち続け、10000 は判断日（d3〜d7 の 5 日）ごとに枠がなくて買えない
        $result = $this->backtest($this->condition(), [
            '10000' => [100, 101, 102, 103, 104, 105, 106, 107],
            '20000' => [100, 102, 104, 106, 108, 110, 112, 114],
        ]);

        $this->assertSame([5, 5], [$result->summary['missed_buy_count'], $result->summary['missed_buy_days']]);
    }

    public function test_点数の元を出来高倍率にすると出来高が増えた銘柄を買う(): void
    {
        $bar = fn (array $closes, array $volumes) => array_map(fn ($c, $v) => [$c - 0.5, $c, $c, $c - 1, $v], $closes, $volumes);
        $series = [
            '10000' => $bar([100, 101, 102, 103, 104, 105, 106, 107], [1000, 1000, 4000, 1000, 1000, 1000, 1000, 1000]), // d3 に出来高 4 倍
            '20000' => $bar([100, 102, 104, 106, 108, 110, 112, 114], [1000, 1000, 1000, 1000, 1000, 1000, 1000, 1000]), // 上昇率は高い
        ];
        $byMa = $this->backtest($this->condition(['buy_volume' => ['period' => 2, 'min_ratio' => null]]), $series);
        $byVolume = $this->backtest($this->condition(['buy_volume' => ['period' => 2, 'min_ratio' => null], 'score_source' => 'volume_ratio']), $series);

        $this->assertSame('20000', $byMa->trades[0]['code']);
        $this->assertSame('10000', $byVolume->trades[0]['code']);
        $this->assertSame(['rank' => 1, 'score' => '4.00', 'volume_ratio' => '4.00'], array_diff_key($byVolume->trades[0]['reason'], ['rates' => 0]));
    }

    public function test_株価条件外は理由を付けて飛ばす(): void
    {
        $series = ['30000' => [2000, 2010, 2020, 2030, 2040, 2050, 2060, 2070], '20000' => [50, 50.2, 50.4, 50.6, 50.8, 51, 51.2, 51.4]];
        $source = new ArrayPriceSource(self::DAYS, $series);
        $seen = [];
        (new BacktestEngine)->run($this->condition(['price_min' => 60]), $source, self::DAYS, '2025-01-03', '2025-01-06', ['30000', '20000'],
            $source->lastDataDates(), $source->latestDataDate(),
            onCandidates: function (string $date, array $candidates) use (&$seen) {
                $seen[$date] = array_column($candidates, 'skip_reason', 'code');
            });

        $this->assertSame(['30000' => BacktestEngine::SKIP_PRICE_OVER, '20000' => BacktestEngine::SKIP_PRICE_UNDER], $seen['2025-01-03']);
    }
}

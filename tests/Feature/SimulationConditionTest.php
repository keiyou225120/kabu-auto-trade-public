<?php

namespace Tests\Feature;

use App\Models\BacktestRun;
use App\Models\SimulationCondition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 売買ルールの CRUD とバリデーション（docs/02 §5、04 §4〜6）
 */
class SimulationConditionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    /** 画面から送られる形の正しい入力 */
    private function validInput(array $overrides = []): array
    {
        return array_replace([
            'name' => 'パーフェクトオーダー',
            'capital' => '1000000',
            'target_holdings' => '5',
            'buy_timing' => 'open',
            'sell_timing' => 'close',
            'memo' => 'テスト用',
            'buy_mas' => [
                '0' => ['period' => '5', 'min_rate' => '0', 'weight' => '1'],
                '7' => ['period' => '25', 'min_rate' => '-0.2', 'weight' => '1.5'],
            ],
            'buy_relations' => ['3' => ['a' => '5', 'b' => '25']],
            'price_max' => '2000',
            'price_min' => '',
            'sell_rank_enabled' => '1',
            'sell_rank_n' => '10',
            'sell_ma_changes' => ['0' => ['period' => '25', 'threshold' => '-0.3']], // B は OFF なので捨てられる
            'sell_crosses' => [],
        ], $overrides);
    }

    public function test_登録すると詳細画面へ移り行番号を詰めて保存する(): void
    {
        $response = $this->post('/conditions', $this->validInput());

        $condition = SimulationCondition::sole();
        $response->assertRedirect("/conditions/{$condition->id}")->assertSessionHas('success');

        $this->assertSame(1_000_000, $condition->capital);
        $this->assertSame([
            ['period' => 5, 'min_rate' => '0', 'weight' => '1'],
            ['period' => 25, 'min_rate' => '-0.2', 'weight' => '1.5'],
        ], $condition->buy_mas);
        $this->assertSame([['a' => 5, 'b' => 25]], $condition->buy_relations);
        $this->assertNull($condition->price_min);
        $this->assertTrue($condition->sell_rank_enabled);
        $this->assertFalse($condition->sell_ma_change_enabled);
        $this->assertSame([], $condition->sell_ma_changes);
    }

    public function test_一覧詳細編集画面が表示できる(): void
    {
        $this->post('/conditions', $this->validInput());
        $condition = SimulationCondition::sole();

        $this->get('/conditions')->assertOk()->assertSee('パーフェクトオーダー')->assertSee('5/25')->assertSee('1,000,000');
        $this->get("/conditions/{$condition->id}")->assertOk()->assertSee('MA5 ＞ MA25')->assertSee('200,000 円');
        $this->get("/conditions/{$condition->id}/edit")->assertOk()->assertSee('パーフェクトオーダー');
        $this->get('/conditions/create')->assertOk()->assertSee('value="75"', false);
    }

    public function test_編集で保存した内容に置き換わる(): void
    {
        $this->post('/conditions', $this->validInput());
        $condition = SimulationCondition::sole();

        $this->put("/conditions/{$condition->id}", $this->validInput([
            'name' => '変更後',
            'sell_rank_enabled' => '0',
            'sell_cross_enabled' => '1',
            'sell_crosses' => ['0' => ['a' => '5', 'b' => '25']],
        ]))->assertRedirect("/conditions/{$condition->id}");

        $condition->refresh();
        $this->assertSame('変更後', $condition->name);
        $this->assertFalse($condition->sell_rank_enabled);
        $this->assertNull($condition->sell_rank_n);
        $this->assertSame([['a' => 5, 'b' => 25]], $condition->sell_crosses);
    }

    public function test_同じ名前は登録できないが自分自身の編集では使える(): void
    {
        $this->post('/conditions', $this->validInput());
        $condition = SimulationCondition::sole();

        $this->post('/conditions', $this->validInput())->assertSessionHasErrors('name');
        $this->put("/conditions/{$condition->id}", $this->validInput())->assertSessionHasNoErrors();
    }

    public function test_削除すると一覧へ戻る(): void
    {
        $this->post('/conditions', $this->validInput());
        $condition = SimulationCondition::sole();

        $this->delete("/conditions/{$condition->id}")->assertRedirect('/conditions');
        $this->assertSame(0, SimulationCondition::count());
    }

    public function test_一覧は全列で並べ替えられ売買ルール名で検索でき50件ずつページ分けする(): void
    {
        SimulationCondition::factory()->create(['name' => 'B条件', 'capital' => 3_000_000, 'target_holdings' => 3, 'buy_mas' => [['period' => 25, 'min_rate' => '0', 'weight' => '1']]]);
        SimulationCondition::factory()->create(['name' => 'A条件', 'capital' => 1_000_000, 'target_holdings' => 10, 'buy_mas' => [['period' => 5, 'min_rate' => '0', 'weight' => '1']]]);
        $names = fn (string $q) => $this->get("/conditions?{$q}")->assertOk()->viewData('conditions')->pluck('name')->all();

        $this->assertSame(['A条件', 'B条件'], $names('sort=name&dir=asc'));
        $this->assertSame(['B条件', 'A条件'], $names('sort=capital&dir=desc'));
        $this->assertSame(['A条件', 'B条件'], $names('sort=target_holdings&dir=desc'));
        $this->assertSame(['A条件', 'B条件'], $names('sort=buy_mas&dir=asc'));
        foreach (['sell_groups', 'updated_at'] as $key) {
            $this->assertCount(2, $names("sort={$key}&dir=asc"));
        }
        $this->assertSame(['B条件'], $names('q=B'));

        SimulationCondition::factory()->count(50)->create();
        $page = $this->get('/conditions')->viewData('conditions');
        $this->assertSame([50, 52], [$page->perPage(), $page->total()]);
        $this->assertCount(2, $this->get('/conditions?page=2')->viewData('conditions'));
    }

    public function test_選んだ条件をまとめて削除しても結果は残る(): void
    {
        [$a, $b, $c] = SimulationCondition::factory()->count(3)->create()->all();
        $run = BacktestRun::create(['simulation_condition_id' => $a->id, 'condition_name' => $a->name, 'condition_snapshot' => [], 'start_date' => '2025-01-09', 'end_date' => '2025-01-16', 'status' => 'completed']);

        $this->from('/conditions')->delete('/conditions', ['ids' => [$a->id, $b->id]])
            ->assertRedirect('/conditions')->assertSessionHas('success', '2 件の売買ルールを削除しました');

        $this->assertSame([$c->id], SimulationCondition::pluck('id')->all());
        $this->assertNull($run->fresh()->simulation_condition_id); // 結果は残り、条件とのつながりだけ外れる
        $this->get('/conditions')->assertOk()->assertSee('表示中をすべて選ぶ')->assertSee('選択を解除');
    }

    #[DataProvider('invalidInputs')]
    public function test_入力エラー(array $overrides, string $errorKey, string $message): void
    {
        $this->post('/conditions', $this->validInput($overrides))
            ->assertSessionHasErrors([$errorKey => $message]);

        $this->assertSame(0, SimulationCondition::count());
    }

    public static function invalidInputs(): array
    {
        return [
            '売買ルール名が空' => [['name' => ''], 'name', '売買ルール名 を入力してください。'],
            '買いMAなし' => [['buy_mas' => [], 'buy_relations' => []], 'buy_mas', '買い MA を 1 本以上登録してください'],
            '買いMAが6本' => [['buy_mas' => array_map(fn ($p) => ['period' => (string) $p, 'min_rate' => '0', 'weight' => '1'], [5, 10, 20, 25, 50, 75])], 'buy_mas', '買い MA は 5 件以下にしてください。'],
            'MA期間が重複' => [['buy_mas' => [['period' => '5', 'min_rate' => '0', 'weight' => '1'], ['period' => '5', 'min_rate' => '0', 'weight' => '1']], 'buy_relations' => []], 'buy_mas.0.period', '同じ期間の MA が重複しています'],
            'MA期間が0' => [['buy_mas' => [['period' => '0', 'min_rate' => '0', 'weight' => '1']], 'buy_relations' => []], 'buy_mas.0.period', 'MA 期間 は 1 以上にしてください。'],
            '上昇率が数値でない' => [['buy_mas' => [['period' => '5', 'min_rate' => 'abc', 'weight' => '1']], 'buy_relations' => []], 'buy_mas.0.min_rate', '最低上昇率 は小数で入力してください（例：0.5、0、-0.2。小数点以下 6 桁まで）'],
            '上下関係で同じMA' => [['buy_relations' => [['a' => '5', 'b' => '5']]], 'buy_relations.0.a', '左右には別のものを指定してください'],
            '上下関係で株価同士' => [['buy_relations' => [['a' => 'price', 'b' => 'price']]], 'buy_relations.0.a', '左右には別のものを指定してください'],
            '上下関係に未登録のMA' => [['buy_relations' => [['a' => '5', 'b' => '75']]], 'buy_relations.0.a', '株価か、上の買い MA に登録した期間を選んでください'],
            '抜け条件に未登録のMA' => [['buy_crosses' => [['x' => 'price', 'y' => '75', 'days' => '3']]], 'buy_crosses.0.x', '株価か、上の買い MA に登録した期間を選んでください'],
            '抜け条件で同じMA' => [['buy_crosses' => [['x' => '5', 'y' => '5', 'days' => '3']]], 'buy_crosses.0.x', '左右には別のものを指定してください'],
            '抜け条件の日数が0' => [['buy_crosses' => [['x' => '5', 'y' => '25', 'days' => '0']]], 'buy_crosses.0.days', '日数 は 1 以上にしてください。'],
            '抜け条件の日数が61' => [['buy_crosses' => [['x' => '5', 'y' => '25', 'days' => '61']]], 'buy_crosses.0.days', '日数 は 60 以下にしてください。'],
            '抜け条件の日数が空' => [['buy_crosses' => [['x' => '5', 'y' => '25', 'days' => '']]], 'buy_crosses.0.days', '日数 を入力してください。'],
            '株価上限が最大値超え' => [['price_max' => '2001'], 'price_max', '株価上限は 1 銘柄あたりの予算 ÷ 100（2,000 円）以下にしてください'],
            '予算が小さすぎる' => [['capital' => '499', 'price_max' => '1'], 'capital', '1 銘柄あたりの予算が 100 円未満です。運用金額を増やすか、目標保有銘柄数を減らしてください'],
            '下限が上限より大きい' => [['price_min' => '2001', 'price_max' => '2000'], 'price_min', '株価下限は株価上限以下にしてください'],
            '売りグループが全部OFF' => [['sell_rank_enabled' => '0'], 'sell_groups', '売り条件は A〜F のうち少なくとも 1 つを使用してください'],
            '高値更新の期間が1' => [['buy_breakout_enabled' => '1', 'buy_breakout_period' => '1', 'buy_breakout_days' => '3'], 'buy_breakout_period', '期間 は 2 以上にしてください。'],
            '高値更新の日数が61' => [['buy_breakout_enabled' => '1', 'buy_breakout_period' => '20', 'buy_breakout_days' => '61'], 'buy_breakout_days', '日数 は 60 以下にしてください。'],
            '出来高の期間が空' => [['buy_volume_enabled' => '1', 'buy_volume_period' => ''], 'buy_volume_period', '期間 を入力してください。'],
            '出来高の最低倍率が0' => [['buy_volume_enabled' => '1', 'buy_volume_period' => '20', 'buy_volume_min_ratio' => '0'], 'buy_volume_min_ratio', '最低倍率は 0 より大きくしてください（使わないときは空欄）'],
            'MA1本の期間が選べない値' => [['score_source' => 'ma_single', 'score_period' => '7'], 'score_period', '並べ方の期間は 5・10・15・20・25・30・35・40・45・50・55・60・65・70・75・80・85・90・95・100 から選んでください'],
            '値動きの日数が選べない値' => [['score_source' => 'volatility', 'score_period' => '30'], 'score_period', '並べ方の期間は 20・60 から選んでください'],
            '並べ方の期間がない' => [['score_source' => 'ma_single'], 'score_period', '並べ方の期間 を入力してください。'],
            '並べ方の向きが不正' => [['score_order' => 'up'], 'score_order', '選択した 並べ方の向き は正しくありません。'],
            '上昇率の上限が最低以下' => [['buy_mas' => [['period' => '5', 'min_rate' => '0.5', 'max_rate' => '0.5', 'weight' => '1']], 'buy_relations' => []], 'buy_mas.0.max_rate', '上限は最低上昇率より大きくしてください（使わないときは空欄）'],
            '値動きの下限上限が両方空' => [['buy_volatility_enabled' => '1', 'buy_volatility_period' => '20', 'buy_volatility_min' => '', 'buy_volatility_max' => ''], 'buy_volatility_min', '値動きの大きさを使うときは、下限と上限の少なくとも一方を入力してください'],
            '値動きの上限が下限以下' => [['buy_volatility_enabled' => '1', 'buy_volatility_period' => '20', 'buy_volatility_min' => '2', 'buy_volatility_max' => '1.5'], 'buy_volatility_max', '上限は下限より大きくしてください'],
            '値動きの日数が1' => [['buy_volatility_enabled' => '1', 'buy_volatility_period' => '1', 'buy_volatility_min' => '1'], 'buy_volatility_period', '日数 は 2 以上にしてください。'],
            '売りDの下げ幅が0' => [['sell_trailing_enabled' => '1', 'sell_trailing_pct' => '0'], 'sell_trailing_pct', '下げ幅は 0 より大きく 100 未満にしてください'],
            '売りDの下げ幅が100' => [['sell_trailing_enabled' => '1', 'sell_trailing_pct' => '100'], 'sell_trailing_pct', '下げ幅は 0 より大きく 100 未満にしてください'],
            '売りDの下げ幅が数でない' => [['sell_trailing_enabled' => '1', 'sell_trailing_pct' => '-5'], 'sell_trailing_pct', '下げ幅 は 0 より大きい数で入力してください（例：10、2.5）'],
            '売りEの日数が空' => [['sell_time_enabled' => '1', 'sell_time_days' => ''], 'sell_time_days', '日数 を入力してください。'],
            '売りEの日数が251' => [['sell_time_enabled' => '1', 'sell_time_days' => '251'], 'sell_time_days', '日数 は 250 以下にしてください。'],
            '売りFが両方空' => [['sell_bracket_enabled' => '1', 'sell_take_profit_pct' => '', 'sell_stop_loss_pct' => ''], 'sell_take_profit_pct', '売り条件 F を使うときは、利確と損切りの少なくとも一方を入力してください'],
            '売りFの利確が1000超' => [['sell_bracket_enabled' => '1', 'sell_take_profit_pct' => '1000.5'], 'sell_take_profit_pct', '利確は 0 より大きく 1000 以下にしてください'],
            '売りFの損切りが100' => [['sell_bracket_enabled' => '1', 'sell_stop_loss_pct' => '100'], 'sell_stop_loss_pct', '損切りは 0 より大きく 100 未満にしてください'],
            '売りAがONで順位なし' => [['sell_rank_n' => ''], 'sell_rank_n', '保持する順位 を入力してください。'],
            '売りBがONで条件0件' => [['sell_ma_change_enabled' => '1', 'sell_ma_changes' => []], 'sell_ma_changes', '売り条件 B を使うときは、条件を 1 件以上登録してください'],
            '売りCで同じMA' => [['sell_cross_enabled' => '1', 'sell_crosses' => [['a' => '25', 'b' => '25']]], 'sell_crosses.0.a', '左右には別の MA を指定してください'],
        ];
    }

    public function test_上下関係と抜け条件に株価を選んで保存できる(): void
    {
        $this->post('/conditions', $this->validInput([
            'buy_relations' => ['2' => ['a' => 'price', 'b' => '25']],
            'buy_crosses' => ['4' => ['x' => '5', 'y' => '25', 'days' => '3'], '9' => ['x' => 'price', 'y' => '5', 'days' => '1']],
        ]))->assertSessionHasNoErrors();

        $condition = SimulationCondition::sole();
        $this->assertSame([['a' => 'price', 'b' => 25]], $condition->buy_relations);
        $this->assertSame([['x' => 5, 'y' => 25, 'days' => 3], ['x' => 'price', 'y' => 5, 'days' => 1]], $condition->buy_crosses);
        $this->assertSame($condition->buy_crosses, $condition->toSnapshot()['buy_crosses']);

        $this->get("/conditions/{$condition->id}")->assertOk()
            ->assertSee('株価 ＞ MA25')
            ->assertSee('MA5 が MA25 を上に抜けてから 3 日以内')
            ->assertSee('株価 が MA5 を上に抜けてから 1 日以内');
        $this->get("/conditions/{$condition->id}/edit")->assertOk();
    }

    public function test_買いMAにMA1を登録して上下関係でも使える(): void
    {
        $this->post('/conditions', $this->validInput([
            'buy_mas' => ['0' => ['period' => '1', 'min_rate' => '0', 'weight' => '0'], '1' => ['period' => '5', 'min_rate' => '0', 'weight' => '1']],
            'buy_relations' => ['0' => ['a' => '1', 'b' => '5']],
        ]))->assertSessionHasNoErrors();

        $condition = SimulationCondition::sole();
        $this->assertSame(1, $condition->buy_mas[0]['period']);
        $this->assertSame([['a' => 1, 'b' => 5]], $condition->buy_relations);
    }

    public function test_上昇率の上限と値動きの大きさを保存して詳細に表示する(): void
    {
        $this->post('/conditions', $this->validInput([
            'buy_mas' => ['0' => ['period' => '20', 'min_rate' => '0.1', 'max_rate' => '1.4', 'weight' => '1'], '1' => ['period' => '5', 'min_rate' => '0', 'max_rate' => '', 'weight' => '0']],
            'buy_relations' => [],
            'buy_volatility_enabled' => '1', 'buy_volatility_period' => '20', 'buy_volatility_min' => '1.2859', 'buy_volatility_max' => '2.2211',
        ]))->assertSessionHasNoErrors();

        $condition = SimulationCondition::sole();
        $this->assertSame([['period' => 20, 'min_rate' => '0.1', 'max_rate' => '1.4', 'weight' => '1'], ['period' => 5, 'min_rate' => '0', 'weight' => '0']], $condition->buy_mas);
        $this->assertSame(['period' => 20, 'min' => '1.2859', 'max' => '2.2211'], $condition->buy_volatility);
        $this->assertSame($condition->buy_volatility, $condition->toSnapshot()['buy_volatility']);
        $this->get("/conditions/{$condition->id}")->assertOk()->assertSee('0.1 % 以上、1.4 % 未満')->assertSee('直近 20 営業日の前日比の標準偏差が 1.2859% 以上 2.2211% 未満');
        $this->get("/conditions/{$condition->id}/edit")->assertOk()->assertSee('value="1.4"', false)->assertSee('value="2.2211"', false);
    }

    public function test_並べ方と向きと下限なしを保存して詳細と編集画面に出す(): void
    {
        $this->post('/conditions', $this->validInput([
            'buy_mas' => ['0' => ['period' => '20', 'min_rate' => '', 'max_rate' => '-1.0', 'weight' => '1']],
            'buy_relations' => [],
            'score_source' => 'ma_single', 'score_period' => '15', 'score_order' => 'asc',
        ]))->assertSessionHasNoErrors();

        $condition = SimulationCondition::sole();
        $this->assertSame([['period' => 20, 'min_rate' => null, 'max_rate' => '-1.0', 'weight' => '1']], $condition->buy_mas);
        $this->assertSame(['ma_single', 15, 'asc'], [$condition->score_source, $condition->score_period, $condition->score_order]);
        $this->assertSame(['ma_single', 15, 'asc'], array_values(array_intersect_key($condition->toSnapshot(), array_flip(['score_source', 'score_period', 'score_order']))));
        $this->get("/conditions/{$condition->id}")->assertOk()->assertSee('-1.0 % 未満')->assertSee('MA15 の上昇率の低い順');
        $this->get("/conditions/{$condition->id}/edit")->assertOk()->assertSee('並べ方（買う順番）')->assertSee('<option value="15" selected>MA15</option>', false);

        // 期間を使わない並べ方では、期間は保存しない。向きを送らなければ高い順
        // 売買代金は、空（判断日 1 日）か 20・60 営業日平均だけ（2026-11-19）
        $this->put("/conditions/{$condition->id}", $this->validInput(['score_source' => 'turnover', 'score_period' => '15']))->assertSessionHasErrors('score_period');
        $this->put("/conditions/{$condition->id}", $this->validInput(['score_source' => 'turnover', 'score_period' => '']))->assertSessionHasNoErrors();
        $this->assertSame(['turnover', null, 'desc'], [$condition->fresh()->score_source, $condition->fresh()->score_period, $condition->fresh()->score_order]);
        $this->put("/conditions/{$condition->id}", $this->validInput(['score_source' => 'turnover', 'score_period' => '20']))->assertSessionHasNoErrors();
        $this->assertSame(20, $condition->fresh()->score_period);
        $this->get("/conditions/{$condition->id}")->assertSee('売買代金（20 営業日平均）の高い順');
    }

    public function test_抜け条件を登録しなければ空で保存される(): void
    {
        $this->post('/conditions', $this->validInput());

        $this->assertSame([], SimulationCondition::sole()->buy_crosses);
    }

    public function test_売りdefを保存して詳細に表示する(): void
    {
        $this->post('/conditions', $this->validInput([
            'sell_rank_enabled' => '0',
            'sell_trailing_enabled' => '1', 'sell_trailing_pct' => '10',
            'sell_time_enabled' => '1', 'sell_time_days' => '5',
            'sell_bracket_enabled' => '1', 'sell_take_profit_pct' => '', 'sell_stop_loss_pct' => '2.5',
        ]))->assertSessionHasNoErrors();

        $condition = SimulationCondition::sole();
        $this->assertSame(
            [true, '10', true, 5, true, null, '2.5'],
            [$condition->sell_trailing_enabled, $condition->sell_trailing_pct, $condition->sell_time_enabled, $condition->sell_time_days,
                $condition->sell_bracket_enabled, $condition->sell_take_profit_pct, $condition->sell_stop_loss_pct],
        );
        $this->assertSame('D・E・F', $condition->sellGroupsLabel());
        $this->assertSame('2.5', $condition->toSnapshot()['sell_stop_loss_pct']);

        $this->get("/conditions/{$condition->id}")->assertOk()
            ->assertSee('最高値から 10 % 下がったら')
            ->assertSee('買ってから 5 営業日')
            ->assertSee('買値 −2.5 %');
    }

    public function test_offにした売りdefの値は保存しない(): void
    {
        $this->post('/conditions', $this->validInput([
            'sell_trailing_enabled' => '0', 'sell_trailing_pct' => 'abc',
            'sell_time_enabled' => '0', 'sell_time_days' => '5',
            'sell_bracket_enabled' => '0', 'sell_stop_loss_pct' => '5',
        ]))->assertSessionHasNoErrors();

        $condition = SimulationCondition::sole();
        $this->assertSame([false, null, null, null], [$condition->sell_trailing_enabled, $condition->sell_trailing_pct, $condition->sell_time_days, $condition->sell_stop_loss_pct]);
    }

    public function test_高値更新と出来高倍率と点数の元を保存して詳細に表示する(): void
    {
        $this->post('/conditions', $this->validInput([
            'buy_breakout_enabled' => '1', 'buy_breakout_period' => '20', 'buy_breakout_days' => '3',
            'buy_volume_enabled' => '1', 'buy_volume_period' => '10', 'buy_volume_min_ratio' => '',
            'score_source' => 'volume_ratio',
        ]))->assertSessionHasNoErrors();

        $condition = SimulationCondition::sole();
        $this->assertSame(['period' => 20, 'days' => 3], $condition->buy_breakout);
        $this->assertSame(['period' => 10, 'min_ratio' => null], $condition->buy_volume);
        $this->assertSame('volume_ratio', $condition->toSnapshot()['score_source']);

        $this->get("/conditions/{$condition->id}")->assertOk()
            ->assertSee('終値が前の 20 営業日の最高値を初めて上回ってから 3 日以内')
            ->assertSee('前の 10 営業日の平均と比べて（絞り込みなし）')
            ->assertSee('出来高倍率');
        $this->get("/conditions/{$condition->id}/edit")->assertOk();
    }

    public function test_高値更新と出来高を使わなければnullで点数はma上昇率(): void
    {
        $this->post('/conditions', $this->validInput(['buy_breakout_period' => '20', 'buy_volume_period' => 'x']))->assertSessionHasNoErrors();

        $condition = SimulationCondition::sole();
        $this->assertSame([null, null, 'ma_rate'], [$condition->buy_breakout, $condition->buy_volume, $condition->score_source]);
    }

    public function test_offの売りグループの入力は検査しない(): void
    {
        $this->post('/conditions', $this->validInput([
            'sell_cross_enabled' => '0',
            'sell_crosses' => [['a' => '', 'b' => 'x']],
        ]))->assertSessionHasNoErrors();
    }

    public function test_スナップショットに条件全体が入る(): void
    {
        $this->post('/conditions', $this->validInput());
        $snapshot = SimulationCondition::sole()->toSnapshot();

        $this->assertSame('パーフェクトオーダー', $snapshot['name']);
        $this->assertSame([['a' => 5, 'b' => 25]], $snapshot['buy_relations']);
        $this->assertSame(2000, $snapshot['price_max']);
    }

    public function test_複製すると中身入りの新規登録画面が開き名前の重複を避ける(): void
    {
        $this->post('/conditions', $this->validInput());
        $condition = SimulationCondition::sole();

        $this->get("/conditions/create?copy_from={$condition->id}")->assertOk()
            ->assertSee('売買ルール「パーフェクトオーダー」の内容をコピーしています')
            ->assertSee('value="パーフェクトオーダー（コピー）"', false)
            ->assertSee('value="-0.2"', false);
        $this->assertSame(1, SimulationCondition::count()); // 開いただけでは保存しない

        $this->post('/conditions', $this->validInput(['name' => 'パーフェクトオーダー（コピー）']));
        $this->assertSame('パーフェクトオーダー（コピー 2）', $condition->replicateForCopy()->name);

        $this->get('/conditions')->assertSee('複製');
        $this->get('/conditions/create?copy_from=9999')->assertNotFound();
    }

    public function test_判断の日と下位を外すと株価の範囲の当て方を保存し_MAなしでも売買代金で並べられる(): void
    {
        $this->post('/conditions', $this->validInput([
            'buy_mas' => [], 'buy_relations' => [], 'score_source' => 'turnover', 'score_period' => '20',
            'decision_frequency' => 'month_end', 'cut_factors' => ['high52', 'mom12_1', 'ret1m'], 'cut_pct' => '30', 'price_filter' => 'before_raw',
        ]))->assertSessionHasNoErrors();
        $c = SimulationCondition::sole();
        $this->assertSame(['month_end', ['high52', 'mom12_1', 'ret1m'], 'before_raw', []], [$c->decision_frequency, $c->cut_factors, $c->price_filter, $c->buy_mas]);
        $snapshot = $c->toSnapshot();
        $condition = \App\Domain\Backtest\BacktestCondition::fromSnapshot($snapshot);
        $this->assertTrue($condition->usesCut());
        $this->assertSame(252, $condition->lookbackDays());
        $this->get("/conditions/{$c->id}")->assertOk()->assertSee('月末だけ')->assertSee('52 週高値への近さ・12-1 モメンタム・1 か月の上がり方 のどれかで 30%');

        // 持っている株は上限を超えても持つ：株価の範囲を先に調整前で当てるときだけ（2026-11-28）
        $this->post('/conditions', $this->validInput(['name' => 'y', 'hold_over_max' => '1', 'price_filter' => 'after_adjusted']))->assertSessionHasErrors('hold_over_max');

        // MA で並べるなら MA は 1 本以上、外す割合は 50% まで
        $this->post('/conditions', $this->validInput(['name' => 'x', 'buy_mas' => [], 'score_source' => 'ma_rate']))->assertSessionHasErrors('buy_mas');
        $this->post('/conditions', $this->validInput(['name' => 'y', 'cut_factors' => ['ret1m'], 'cut_pct' => '60']))->assertSessionHasErrors('cut_pct');
    }
}


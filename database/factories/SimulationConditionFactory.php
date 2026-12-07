<?php

namespace Database\Factories;

use App\Models\SimulationCondition;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * テスト用のシミュレーション条件。新規登録画面の初期値（SimulationCondition::defaults()）をもとに、名前だけ毎回変える
 *
 * @extends Factory<SimulationCondition>
 */
class SimulationConditionFactory extends Factory
{
    protected $model = SimulationCondition::class;

    public function definition(): array
    {
        $defaults = SimulationCondition::defaults();

        return [
            'name' => '条件 '.$this->faker->unique()->numerify('####'),
            'capital' => $defaults->capital,
            'target_holdings' => $defaults->target_holdings,
            'buy_timing' => $defaults->buy_timing,
            'sell_timing' => $defaults->sell_timing,
            'target_markets' => $defaults->target_markets,
            'memo' => null,
            'buy_mas' => $defaults->buy_mas,
            'buy_relations' => $defaults->buy_relations,
            'price_max' => $defaults->price_max,
            'price_min' => null,
            'sell_rank_enabled' => $defaults->sell_rank_enabled,
            'sell_rank_n' => $defaults->sell_rank_n,
            'sell_ma_change_enabled' => false,
            'sell_ma_changes' => [],
            'sell_cross_enabled' => false,
            'sell_crosses' => [],
        ];
    }
}

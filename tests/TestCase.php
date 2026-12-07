<?php

namespace Tests;

use App\Models\Portfolio;
use App\Models\SimulationCondition;
use App\Services\Backtest\BacktestTarget;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * 売買ルールを使う運用を作る（テスト用。運用額・保有数はルールの値。2026-11-24 に手順をなくしたので、運用はいつも売買ルールを使う）
     *
     * @param  array<string, mixed>  $attributes  運用の値（name・kind・last_decision_on など）
     * @param  array<string, mixed>  $rule  売買ルールの値（capital・target_holdings など）
     */
    protected function makePortfolio(array $attributes = [], array $rule = []): Portfolio
    {
        $condition = SimulationCondition::factory()->create($rule + ['capital' => 3_000_000, 'target_holdings' => 10]);
        $portfolio = new Portfolio(['name' => '本番', 'target' => BacktestTarget::markets(['0111'])]);
        $portfolio->useCondition($condition);
        $portfolio->forceFill($attributes)->save();

        return $portfolio;
    }
}

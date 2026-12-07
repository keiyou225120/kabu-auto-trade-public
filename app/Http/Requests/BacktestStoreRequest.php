<?php

namespace App\Http\Requests;

use App\Models\SimulationCondition;
use App\Models\StockSet;
use App\Services\Backtest\BacktestTarget;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * バックテスト実行の入力チェック。データが足りるかどうかは BacktestPreflight で確かめる
 */
class BacktestStoreRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'condition_id' => ['required', 'integer', 'exists:simulation_conditions,id'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after:start_date'],
            // 対象（docs/03 §13）：市場（1 つ以上）か銘柄セット
            'target_type' => ['required', Rule::in([BacktestTarget::TYPE_MARKETS, BacktestTarget::TYPE_SET])],
            'markets' => ['exclude_unless:target_type,markets', 'required', 'array', 'min:1'],
            'markets.*' => [Rule::in(array_keys(SimulationCondition::MARKETS))],
            'stock_set_id' => ['exclude_unless:target_type,set', 'required', 'integer', 'exists:stock_sets,id'],
        ];
    }

    /** 選んだ対象（BacktestTarget の形） */
    public function target(): array
    {
        return $this->input('target_type') === BacktestTarget::TYPE_SET
            ? BacktestTarget::set(StockSet::findOrFail($this->integer('stock_set_id')))
            : BacktestTarget::markets($this->input('markets', []));
    }

    public function attributes(): array
    {
        return [
            'condition_id' => '売買ルール',
            'start_date' => '開始日',
            'end_date' => '終了日',
            'target_type' => '対象',
            'markets' => '市場',
            'stock_set_id' => '銘柄セット',
        ];
    }

    public function messages(): array
    {
        return [
            'condition_id.required' => '売買ルールを選んでください',
            'end_date.after' => '終了日は開始日より後の日付にしてください',
            'markets.required' => '市場を 1 つ以上選んでください',
            'stock_set_id.required' => '銘柄セットを選んでください',
        ];
    }
}

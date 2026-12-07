<?php

namespace App\Http\Requests;

use App\Models\Portfolio;
use App\Models\SimulationCondition;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * 運用の設定の入力チェック（docs/06 §7・§9）：名前・種類（作るときだけ）・使う売買ルール・対象の市場・CSV の自動書き出し。
 * 運用額・保有数は売買ルールの値を使う（二重に持たない。2026-11-24）
 */
class PortfolioRequest extends FormRequest
{
    public function rules(): array
    {
        $creating = $this->route('portfolio') === null;

        return [
            'name' => ['required', 'string', 'max:50', Rule::unique('portfolios', 'name')->ignore($this->route('portfolio'))],
            'kind' => $creating ? ['required', Rule::in(array_keys(Portfolio::CREATABLE_KINDS))] : ['prohibited'],
            'simulation_condition_id' => ['required', 'integer', Rule::exists('simulation_conditions', 'id')],
            'markets' => ['required', 'array', 'min:1'],
            'markets.*' => [Rule::in(array_keys(SimulationCondition::MARKETS))],
            'csv_auto' => ['boolean'],
        ];
    }

    public function attributes(): array
    {
        return ['name' => '名前', 'kind' => '種類', 'simulation_condition_id' => '売買ルール', 'markets' => '対象の市場', 'csv_auto' => 'CSV の自動書き出し'];
    }

    public function messages(): array
    {
        return ['kind.prohibited' => '種類は、作ったあとは変えられません'];
    }
}

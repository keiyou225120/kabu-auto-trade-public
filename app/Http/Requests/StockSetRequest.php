<?php

namespace App\Http\Requests;

use App\Models\Stock;
use App\Models\StockSet;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * 銘柄セットの登録の入力チェック（docs/01 §10）。
 * 銘柄コードは数千件になることがあるので、画面からはカンマ区切りの 1 つの値（codes）で送る（PHP の入力件数の上限を避けるため）
 */
class StockSetRequest extends FormRequest
{
    /** K 組に分けるときの組数の上限 */
    public const MAX_GROUPS = 50;

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100', Rule::unique('stock_sets', 'name')],
            'memo' => ['nullable', 'string', 'max:2000'],
            'codes' => ['required', 'string'],
            'save_as' => ['required', Rule::in(['single', 'split'])],
            'method' => ['required', Rule::in([StockSet::METHOD_MANUAL, StockSet::METHOD_RANDOM, StockSet::METHOD_MIXED])],
            'seed' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
            'random_count' => ['nullable', 'integer', 'min:1'],
            'history' => ['nullable', 'string', 'max:5000'],
            'groups' => ['exclude_unless:save_as,split', 'required', 'integer', 'min:2', 'max:'.self::MAX_GROUPS],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }
                $codes = $this->codes();
                $known = Stock::whereIn('code', $codes)->count();
                if ($codes === [] || $known !== count($codes)) {
                    $validator->errors()->add('codes', '銘柄を 1 件以上選んでください（登録されていない銘柄コードは使えません）');

                    return;
                }
                if ($this->input('save_as') === 'split') {
                    $groups = (int) $this->input('groups');
                    if ($groups > count($codes)) {
                        $validator->errors()->add('groups', '組数は、選んだ銘柄の数（'.count($codes).' 件）以下にしてください');
                    }
                    $names = array_map(fn ($i) => $this->input('name').'-'.$i, range(1, $groups));
                    if (StockSet::whereIn('name', $names)->exists()) {
                        $validator->errors()->add('name', '「'.$this->input('name').'-1」などの名前のセットがすでにあります。別の名前にしてください');
                    }
                }
            },
        ];
    }

    /** 保存するメモ：入力したメモの下に、画面が作った「作り方の記録」（絞り込みの条件と選び方）を書き足す */
    public function memoWithHistory(): ?string
    {
        $memo = trim((string) $this->input('memo'));
        $history = trim((string) $this->input('history'));
        if ($history === '') {
            return $memo === '' ? null : $memo;
        }

        return trim($memo."\n\n【作り方の記録】\n".$history);
    }

    /** @return list<string> 選んだ銘柄コード（重複を除き、コードの順） */
    public function codes(): array
    {
        $codes = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) $this->input('codes'))))));
        sort($codes, SORT_STRING);

        return $codes;
    }

    public function attributes(): array
    {
        return ['name' => '名前', 'memo' => 'メモ', 'codes' => '銘柄', 'groups' => '組数', 'seed' => '乱数の種'];
    }

    public function messages(): array
    {
        return ['codes.required' => '銘柄を 1 件以上選んでください'];
    }
}

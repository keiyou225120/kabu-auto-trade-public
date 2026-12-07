{{-- 買い MA の 1 行。$key は行の番号（雛形では __KEY__） --}}
@php $cell = 'w-full rounded-md border border-slate-300 px-3 py-2 text-sm focus:border-slate-500 focus:outline-none'; @endphp
<tr data-row class="align-top">
    <td class="py-1 pr-3">
        <input name="buy_mas[{{ $key }}][period]" type="number" min="1" step="1" value="{{ $row['period'] ?? '' }}" class="{{ $cell }}" aria-label="MA 期間（日）" data-ma-period>
        <x-field-error :name="'buy_mas.'.$key.'.period'" />
    </td>
    <td class="py-1 pr-3">
        <input name="buy_mas[{{ $key }}][min_rate]" type="text" inputmode="decimal" value="{{ $row['min_rate'] ?? '' }}" class="{{ $cell }}" aria-label="最低上昇率（%、任意）" placeholder="なし">
        <x-field-error :name="'buy_mas.'.$key.'.min_rate'" />
    </td>
    <td class="py-1 pr-3">
        <input name="buy_mas[{{ $key }}][max_rate]" type="text" inputmode="decimal" value="{{ $row['max_rate'] ?? '' }}" class="{{ $cell }}" aria-label="上昇率の上限（%、任意）" placeholder="なし">
        <x-field-error :name="'buy_mas.'.$key.'.max_rate'" />
    </td>
    <td class="py-1 pr-3" data-weight-cell>
        <input name="buy_mas[{{ $key }}][weight]" type="text" inputmode="decimal" value="{{ $row['weight'] ?? '' }}" class="{{ $cell }}" aria-label="評価係数">
        <x-field-error :name="'buy_mas.'.$key.'.weight'" />
    </td>
    <td class="py-1 text-right">
        <button type="button" class="rounded-md px-2 py-2 text-sm text-red-600 hover:bg-red-50 disabled:cursor-not-allowed disabled:opacity-40" data-remove-row>削除</button>
    </td>
</tr>

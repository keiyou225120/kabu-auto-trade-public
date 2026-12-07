{{-- 売り条件 B の 1 行：MA(期間) の変化率 ≤ 売り基準 --}}
@php $cell = 'rounded-md border border-slate-300 px-3 py-2 text-sm focus:border-slate-500 focus:outline-none'; @endphp
<div data-row>
    <div class="flex flex-wrap items-center gap-2 text-sm">
        MA
        <input name="sell_ma_changes[{{ $key }}][period]" type="number" min="2" step="1" value="{{ $row['period'] ?? '' }}" class="w-24 {{ $cell }}" aria-label="MA 期間（日）">
        日の変化率 ≤
        <input name="sell_ma_changes[{{ $key }}][threshold]" type="text" inputmode="decimal" value="{{ $row['threshold'] ?? '' }}" class="w-28 {{ $cell }}" aria-label="売り基準（%）">
        %
        <button type="button" class="rounded-md px-2 py-1 text-sm text-red-600 hover:bg-red-50" data-remove-row>削除</button>
    </div>
    <x-field-error :name="'sell_ma_changes.'.$key.'.period'" />
    <x-field-error :name="'sell_ma_changes.'.$key.'.threshold'" />
</div>

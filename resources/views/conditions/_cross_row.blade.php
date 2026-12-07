{{--
    買い条件「X が Y を上に抜けてから○日以内」の 1 行（docs/02 §3.2.1）。
    X・Y は株価か、上で登録した買い MA（$periods）から選ぶ。$key は行の番号（雛形では __KEY__）
--}}
@php
    $cell = 'rounded-md border border-slate-300 px-3 py-2 text-sm focus:border-slate-500 focus:outline-none';
    $price = \App\Domain\Backtest\BacktestCondition::PRICE;
@endphp
<div data-row>
    <div class="flex flex-wrap items-center gap-2 text-sm">
        @foreach (['x' => '抜ける側', 'y' => '抜かれる側'] as $side => $aria)
            <select name="buy_crosses[{{ $key }}][{{ $side }}]" class="w-32 {{ $cell }}" aria-label="{{ $aria }}" data-ma-select data-with-price>
                <option value="">選択</option>
                <option value="{{ $price }}" @selected((string) ($row[$side] ?? '') === $price)>株価</option>
                @foreach ($periods as $period)
                    <option value="{{ $period }}" @selected((string) ($row[$side] ?? '') === (string) $period)>MA{{ $period }}</option>
                @endforeach
            </select>
            <span>{{ $side === 'x' ? 'が' : 'を上に抜けてから' }}</span>
        @endforeach
        <input name="buy_crosses[{{ $key }}][days]" type="number" min="1" max="{{ \App\Models\SimulationCondition::MAX_CROSS_DAYS }}" step="1" value="{{ $row['days'] ?? '' }}" class="w-20 {{ $cell }}" aria-label="日数">
        <span>日以内</span>
        <button type="button" class="rounded-md px-2 py-1 text-sm text-red-600 hover:bg-red-50" data-remove-row>削除</button>
    </div>
    <x-field-error :name="'buy_crosses.'.$key.'.x'" />
    <x-field-error :name="'buy_crosses.'.$key.'.y'" />
    <x-field-error :name="'buy_crosses.'.$key.'.days'" />
</div>

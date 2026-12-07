{{--
    a と b の比較 1 行。買いの上下関係（＞）と売り条件 C（＜）で共用する。
    $periods を渡したときは、株価とその期間から選ぶプルダウンにする（買い：株価か上で登録した MA から選ぶ）。
    null のときは期間を自由に入力する（売り C：買い用 MA とは独立）。
--}}
@php $cell = 'rounded-md border border-slate-300 px-3 py-2 text-sm focus:border-slate-500 focus:outline-none'; @endphp
<div data-row>
    <div class="flex flex-wrap items-center gap-2 text-sm">
        @foreach (['a', 'b'] as $side)
            @if (! $loop->first)
                <span class="font-bold">{{ $operator }}</span>
            @endif
            @if ($periods !== null)
                <select name="{{ $prefix }}[{{ $key }}][{{ $side }}]" class="w-32 {{ $cell }}" aria-label="{{ $side === 'a' ? '左' : '右' }}" data-ma-select data-with-price>
                    <option value="">選択</option>
                    <option value="{{ \App\Domain\Backtest\BacktestCondition::PRICE }}" @selected((string) ($row[$side] ?? '') === \App\Domain\Backtest\BacktestCondition::PRICE)>株価</option>
                    @foreach ($periods as $period)
                        <option value="{{ $period }}" @selected((string) ($row[$side] ?? '') === (string) $period)>MA{{ $period }}</option>
                    @endforeach
                </select>
            @else
                <span>MA</span>
                <input name="{{ $prefix }}[{{ $key }}][{{ $side }}]" type="number" min="2" step="1" value="{{ $row[$side] ?? '' }}" class="w-24 {{ $cell }}" aria-label="MA({{ $side }}) の期間">
            @endif
        @endforeach
        <button type="button" class="rounded-md px-2 py-1 text-sm text-red-600 hover:bg-red-50" data-remove-row>削除</button>
    </div>
    <x-field-error :name="$prefix.'.'.$key.'.a'" />
    <x-field-error :name="$prefix.'.'.$key.'.b'" />
</div>

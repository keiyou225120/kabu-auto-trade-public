{{--
    銘柄セットの登録（docs/04 §17）。全銘柄を表に出し、resources/js/stock-set.js が絞り込み・並べ替え・選択を行う。
    選んだ銘柄コードは、保存のときにカンマ区切りの 1 つの値（codes）にして送る
--}}
@extends('layouts.app')

@section('title', '銘柄セットを作る')
@section('heading', '銘柄セットを作る')

@php
    $input = 'rounded-md border border-slate-300 bg-white px-2 py-1.5';
    $pageData = [
        'stocks' => $stocks,
        'selected' => old('codes') ? explode(',', old('codes')) : $selected, // 入力エラーで戻ったときは、選んでいた銘柄のまま
        'markets' => $markets,
        'sectors' => $sectors,
        'pickUrl' => route('stock-sets.pick'),
        'returnsUrl' => route('stock-sets.returns'),
    ];
@endphp

@section('content')
    <script type="application/json" id="stock-set-data">@json($pageData)</script>

    <div class="space-y-6" data-stock-set-form>
        <div class="flex flex-wrap items-center gap-3 text-sm">
            <a href="{{ route('stock-sets.index') }}" class="rounded-md border border-slate-300 bg-white px-3 py-1.5 text-slate-700 hover:bg-slate-50">← 銘柄セット一覧へ</a>
            @if ($source)
                <span class="text-slate-600">「{{ $source->name }}」の中身（{{ number_format($source->stock_count) }} 件）を選んだ状態で開いています。</span>
            @endif
        </div>

        {{-- 1. 絞り込み --}}
        <section class="rounded-lg border border-slate-200 bg-white p-6">
            <h2 class="text-lg font-bold text-slate-900">絞り込み</h2>
            <div class="mt-3 grid gap-4 text-sm lg:grid-cols-2">
                <fieldset>
                    <legend class="text-slate-500">市場</legend>
                    <div class="mt-1 flex flex-wrap gap-3">
                        @foreach ($markets as $code => $name)
                            <label class="flex items-center gap-1.5"><input type="checkbox" value="{{ $code }}" data-filter-market checked class="h-4 w-4">{{ $name }}</label>
                        @endforeach
                    </div>
                </fieldset>
                <fieldset>
                    <legend class="text-slate-500">種類</legend>
                    <div class="mt-1 flex flex-wrap gap-3">
                        <label class="flex items-center gap-1.5"><input type="checkbox" value="1" data-filter-common checked class="h-4 w-4">普通株</label>
                        <label class="flex items-center gap-1.5"><input type="checkbox" value="0" data-filter-common checked class="h-4 w-4">普通株以外（ETF・REIT・優先株など）</label>
                    </div>
                </fieldset>
                <label>
                    <span class="block text-slate-500">業種</span>
                    <select data-filter-sector class="mt-1 {{ $input }}">
                        <option value="">すべて</option>
                        @foreach ($sectors as $code => $name)
                            <option value="{{ $code }}">{{ $name }}</option>
                        @endforeach
                    </select>
                </label>
                <div>
                    <span class="block text-slate-500">最新の終値（円）</span>
                    <div class="mt-1 flex items-center gap-2">
                        <input type="number" min="0" data-filter-price-min class="w-28 {{ $input }}" placeholder="下限"> 〜
                        <input type="number" min="0" data-filter-price-max class="w-28 {{ $input }}" placeholder="上限">
                    </div>
                </div>
                <label>
                    <span class="block text-slate-500">名前・コード</span>
                    <input type="search" data-filter-text class="mt-1 w-64 {{ $input }}" placeholder="例：トヨタ、7203、ETF">
                </label>
                <div>
                    <span class="block text-slate-500">期間中の上昇率</span>
                    <div class="mt-1 flex flex-wrap items-center gap-2">
                        <input type="date" data-return-from class="{{ $input }}" aria-label="開始日"> 〜
                        <input type="date" data-return-to class="{{ $input }}" aria-label="終了日">
                        <button type="button" data-return-load class="rounded-md border border-slate-300 px-3 py-1.5 text-slate-700 hover:bg-slate-50">計算する</button>
                    </div>
                    <div class="mt-2 hidden items-center gap-2" data-return-filter>
                        <input type="number" step="0.1" data-filter-return-min class="w-24 {{ $input }}" placeholder="下限"> 〜
                        <input type="number" step="0.1" data-filter-return-max class="w-24 {{ $input }}" placeholder="上限"> %
                    </div>
                    <p class="mt-1 text-xs text-slate-500" data-return-status></p>
                </div>
            </div>
        </section>

        {{-- 2. 選ぶ --}}
        <section class="rounded-lg border border-slate-200 bg-white p-6">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <p class="text-sm text-slate-700">表示 <span class="font-bold" data-count-shown>0</span> 件／選択中 <span class="font-bold" data-count-selected>0</span> 件</p>
                <div class="flex flex-wrap items-center gap-2 text-sm">
                    <label class="flex items-center gap-1.5"><input type="checkbox" data-only-selected class="h-4 w-4">選んだ銘柄だけ表示</label>
                    <button type="button" data-select-shown class="rounded-md border border-slate-300 px-3 py-1.5 text-slate-700 hover:bg-slate-50">表示中をすべて選ぶ</button>
                    <button type="button" data-select-none class="rounded-md border border-slate-300 px-3 py-1.5 text-slate-700 hover:bg-slate-50">選択を解除</button>
                    <span class="ml-2 flex items-center gap-1.5">
                        表示順に上から
                        <input type="number" min="1" data-top-count class="w-20 {{ $input }}" placeholder="件数">
                        件
                        <button type="button" data-top class="rounded-md border border-slate-300 px-3 py-1.5 text-slate-700 hover:bg-slate-50">選んで足す</button>
                    </span>
                    <span class="ml-2 flex items-center gap-1.5">
                        表示中から
                        <input type="number" min="1" data-pick-count class="w-20 {{ $input }}" placeholder="件数">
                        件を無作為に（種
                        <input type="number" min="1" data-pick-seed class="w-28 {{ $input }}" placeholder="空欄で自動">）
                        <button type="button" data-pick class="rounded-md border border-slate-300 px-3 py-1.5 text-slate-700 hover:bg-slate-50">選んで足す</button>
                    </span>
                </div>
            </div>
            <p class="mt-2 text-xs text-slate-500" data-pick-status></p>
            <div class="mt-3 max-h-[32rem] overflow-auto">
                <table class="w-full text-left text-sm">
                    <thead class="sticky top-0 border-b border-slate-200 bg-white whitespace-nowrap text-slate-500">
                        <tr>
                            <th class="px-2 py-2"><span class="sr-only">選択</span></th>
                            <th class="px-2 py-2 font-medium"><button type="button" data-sort="code" class="hover:underline">コード</button></th>
                            <th class="px-2 py-2 font-medium"><button type="button" data-sort="name" class="hover:underline">名前</button></th>
                            <th class="px-2 py-2 font-medium"><button type="button" data-sort="market" class="hover:underline">市場</button></th>
                            <th class="px-2 py-2 font-medium"><button type="button" data-sort="common" class="hover:underline">種類</button></th>
                            <th class="px-2 py-2 font-medium"><button type="button" data-sort="sector" class="hover:underline">業種</button></th>
                            <th class="px-2 py-2 text-right font-medium"><button type="button" data-sort="close" class="hover:underline">最新の終値</button></th>
                            <th class="hidden px-2 py-2 text-right font-medium" data-return-col><button type="button" data-sort="rate" class="hover:underline">期間中の上昇率</button></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100" data-rows></tbody>
                </table>
                <button type="button" data-show-more class="mt-2 hidden rounded-md border border-slate-300 px-3 py-1.5 text-sm text-slate-700 hover:bg-slate-50"></button>
            </div>
            <p class="mt-2 text-xs text-slate-500">表は 200 件ずつ表示します。「表示中をすべて選ぶ」「上から○件」「無作為に○件」は、表に出ていない行も含めて絞り込んだ結果すべてが対象で、まだ選んでいない銘柄だけを足します。選んだ銘柄は、絞り込みや検索を変えても残ります。「上から○件」は見出しで並べ替えた順（例：期間中の上昇率の低い順）です。</p>
        </section>

        {{-- 3. 保存 --}}
        <section class="rounded-lg border border-slate-200 bg-white p-6">
            <h2 class="text-lg font-bold text-slate-900">保存</h2>
            <form method="POST" action="{{ route('stock-sets.store') }}" class="mt-3 grid gap-4 text-sm sm:grid-cols-2" data-save-form>
                @csrf
                <input type="hidden" name="codes" value="{{ old('codes') }}" data-codes>
                <input type="hidden" name="method" value="{{ old('method', 'manual') }}" data-method>
                <input type="hidden" name="seed" value="{{ old('seed') }}" data-seed>
                <input type="hidden" name="random_count" value="{{ old('random_count') }}" data-random-count>
                <input type="hidden" name="history" value="" data-history>
                <label>
                    <span class="block text-slate-500">名前 <span class="text-red-600">*</span></span>
                    <input name="name" value="{{ old('name') }}" class="mt-1 w-full {{ $input }}" placeholder="例：日経・TOPIX連動ETF">
                    <x-field-error name="name" />
                </label>
                <label>
                    <span class="block text-slate-500">メモ（保存するときに、絞り込みの条件と選び方を下に書き足します）</span>
                    <input name="memo" value="{{ old('memo') }}" class="mt-1 w-full {{ $input }}">
                    <x-field-error name="memo" />
                </label>
                <fieldset class="sm:col-span-2">
                    <legend class="text-slate-500">保存のしかた</legend>
                    <div class="mt-1 space-y-2">
                        <label class="flex items-center gap-2"><input type="radio" name="save_as" value="single" @checked(old('save_as', 'single') === 'single') class="h-4 w-4">選んだ銘柄を 1 つのセットにする</label>
                        <label class="flex flex-wrap items-center gap-2">
                            <input type="radio" name="save_as" value="split" @checked(old('save_as') === 'split') class="h-4 w-4">
                            選んだ銘柄を無作為に並べ替えて、重ならないように
                            <input type="number" name="groups" min="2" max="{{ \App\Http\Requests\StockSetRequest::MAX_GROUPS }}" value="{{ old('groups', 2) }}" class="w-16 {{ $input }}">
                            組に分ける（名前は「名前-1」「名前-2」…。種は上の「種」の欄、空欄なら自動）
                        </label>
                        <x-field-error name="groups" />
                    </div>
                </fieldset>
                <x-field-error name="codes" />
                <div class="sm:col-span-2">
                    <button type="submit" class="rounded-md bg-slate-900 px-4 py-2 font-medium text-white hover:bg-slate-700">保存する（<span data-count-selected>0</span> 件）</button>
                </div>
            </form>
        </section>
    </div>

    @push('scripts')
        @vite('resources/js/stock-set.js')
    @endpush
@endsection

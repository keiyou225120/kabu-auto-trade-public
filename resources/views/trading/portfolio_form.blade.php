{{--
    運用の設定（docs/06 §7・§9）：名前・種類（本番／試運転。作るときだけ）・使う売買ルール・対象の市場・CSV の自動書き出し。
    運用額・保有数は売買ルールの値を使う。停止／開始は運用の詳細の画面から
--}}
@extends('layouts.app')

@php $editing = $portfolio->exists; @endphp
@section('title', $editing ? '運用の設定' : '運用を作る')
@section('heading', $editing ? '運用の設定：'.$portfolio->name : '運用を作る')

@section('content')
    @php
        $card = 'rounded-lg border border-slate-200 bg-white p-6';
        $input = 'mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm focus:border-slate-500 focus:outline-none';
        $label = 'block text-sm font-medium text-slate-700';
        $selectedMarkets = old('markets', $portfolio->targetSpec()['markets'] ?? ['0111']);
        $selectedCondition = (int) old('simulation_condition_id', $portfolio->simulation_condition_id ?? $conditions->first()?->id);
    @endphp
    <div class="space-y-6">
        <p><a href="{{ $editing ? route('trading.show', $portfolio) : route('trading.index') }}" class="text-sm text-blue-700 hover:underline">← {{ $editing ? '運用の詳細へ戻る' : '自動運用へ戻る' }}</a></p>

        <section class="{{ $card }}">
            <form method="POST" action="{{ $editing ? route('trading.portfolios.update', $portfolio) : route('trading.portfolios.store') }}" class="grid gap-4 sm:grid-cols-2" novalidate>
                @csrf
                @if ($editing) @method('PUT') @endif
                <div>
                    <label for="name" class="{{ $label }}">名前</label>
                    <input id="name" name="name" type="text" maxlength="50" value="{{ old('name', $portfolio->name) }}" class="{{ $input }}">
                    <x-field-error name="name" />
                </div>
                <div>
                    <span class="{{ $label }}">種類</span>
                    @if ($editing)
                        <p class="mt-2 text-sm text-slate-900">{{ \App\Models\Portfolio::KIND_LABELS[$portfolio->kind] ?? $portfolio->kind }}</p>
                        <p class="mt-1 text-xs text-slate-500">作ったあとは変えられません（帳簿が混ざらないように）。試運転から本番に移るときは、本番の運用を新しく作ります。</p>
                    @else
                        <div class="mt-2 space-y-1 text-sm">
                            @foreach (\App\Models\Portfolio::CREATABLE_KINDS as $value => $kindLabel)
                                <label class="block"><input type="radio" name="kind" value="{{ $value }}" @checked(old('kind', $portfolio->kind) === $value)> {{ $kindLabel }}</label>
                            @endforeach
                        </div>
                        <x-field-error name="kind" />
                        <p class="mt-1 text-xs text-slate-500">本番は kabuステーションに注文を出します（「本番」タブ）。試運転は作り物の証券会社を相手に毎日本番どおり回します（「テストデータ」タブ）。作ったあとは変えられません。</p>
                    @endif
                </div>
                <div class="sm:col-span-2">
                    <label for="simulation_condition_id" class="{{ $label }}">使う売買ルール</label>
                    <select id="simulation_condition_id" name="simulation_condition_id" class="{{ $input }}">
                        @foreach ($conditions as $c)
                            <option value="{{ $c->id }}" @selected($selectedCondition === $c->id)>{{ $c->name }}（{{ number_format($c->capital / 10000) }}万・保有 {{ $c->target_holdings }}）</option>
                        @endforeach
                    </select>
                    <x-field-error name="simulation_condition_id" />
                    <p class="mt-1 text-xs text-slate-500">運用額・保有数は売買ルールの値を使います。使い始めたときの写しで動くので、あとで売買ルールを直しても運用は変わりません。差し替えると最大 DD の最高値を数え直します。</p>
                </div>
                <div>
                    <span class="{{ $label }}">対象の市場</span>
                    <div class="mt-2 flex flex-wrap gap-4 text-sm">
                        @foreach ($markets as $code => $marketLabel)
                            <label><input type="checkbox" name="markets[]" value="{{ $code }}" @checked(in_array($code, $selectedMarkets, true))> {{ $marketLabel }}</label>
                        @endforeach
                    </div>
                    <x-field-error name="markets" />
                    <p class="mt-1 text-xs text-slate-500">その日にこの市場だった普通株を対象にします（バックテストの「対象」と同じ）。</p>
                </div>
                <div>
                    <span class="{{ $label }}">CSV の自動書き出し</span>
                    <input type="hidden" name="csv_auto" value="0">
                    <label class="mt-2 block text-sm"><input type="checkbox" name="csv_auto" value="1" @checked(old('csv_auto', $portfolio->csv_auto))> 判断の日に CSV を書き出す</label>
                    <p class="mt-1 text-xs text-slate-500">置き場所：{{ config('trading.report_dir') }}。OFF でも、運用の詳細の画面から好きな日を選んで書き出せます。判断の日が「毎日」の運用で ON にすると、1 か月で約 20 回分できます。</p>
                </div>
                <div class="sm:col-span-2">
                    <button type="submit" class="rounded-md bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">{{ $editing ? '保存する' : '作る' }}</button>
                </div>
            </form>
        </section>
    </div>
@endsection

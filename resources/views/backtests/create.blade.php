{{--
    バックテスト実行（S5、docs/04 §7）。
    条件と期間を選んで実行すると、同じ画面に戻って実行状況をポーリング表示する（resources/js/backtest-run.js）。
--}}
@extends('layouts.app')

@section('title', 'バックテスト実行')
@section('heading', 'バックテスト実行')

@php
    $input = 'mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm focus:border-slate-500 focus:outline-none';
    $label = 'block text-sm font-medium text-slate-700';
    $active = $runStatus['is_active'] ?? false;
@endphp

@push('scripts')
    @vite('resources/js/backtest-run.js')
@endpush

@section('content')
    {{-- 条件ごとの「選べる期間」と、表示中の実行状況。JS が読む --}}
    <script type="application/json" id="backtest-ranges">@json($ranges)</script>
    <script type="application/json" id="backtest-run-status">@json($runStatus)</script>

    <div class="space-y-6">
        @if ($conditions->isEmpty())
            <div class="rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900">
                売買ルールがまだありません。先に<a href="{{ route('conditions.create') }}" class="font-bold underline">売買ルールを登録</a>してください。
            </div>
        @endif

        @if ($fetchRunning)
            <div class="rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900" role="alert">
                データ取得中のため実行できません。取得完了後に実行してください。
            </div>
        @endif

        @error('run')
            <div class="rounded-lg border border-red-300 bg-red-50 p-4 text-sm text-red-800" role="alert">{{ $message }}</div>
        @enderror

        <form method="POST" action="{{ route('backtests.store') }}" class="rounded-lg border border-slate-200 bg-white p-6" data-backtest-form>
            @csrf
            <div class="grid gap-5 sm:grid-cols-3">
                <div class="sm:col-span-3">
                    <label for="condition_id" class="{{ $label }}">売買ルール <span class="text-red-600">*</span></label>
                    <select id="condition_id" name="condition_id" class="{{ $input }}" data-condition-select>
                        <option value="">選択してください</option>
                        @foreach ($conditions as $condition)
                            <option value="{{ $condition->id }}" @selected((int) $selectedId === $condition->id)>{{ $condition->name }}</option>
                        @endforeach
                    </select>
                    <x-field-error name="condition_id" />
                </div>
                <div>
                    <label for="start_date" class="{{ $label }}">開始日 <span class="text-red-600">*</span></label>
                    <input id="start_date" name="start_date" type="date" value="{{ old('start_date') }}" class="{{ $input }}" data-start-date>
                    <x-field-error name="start_date" />
                </div>
                <div>
                    <label for="end_date" class="{{ $label }}">終了日 <span class="text-red-600">*</span></label>
                    <input id="end_date" name="end_date" type="date" value="{{ old('end_date') }}" class="{{ $input }}" data-end-date>
                    <x-field-error name="end_date" />
                </div>
            </div>
            <p class="mt-3 text-sm text-slate-600" data-range-hint>売買ルールを選ぶと、選択できる期間を表示します。</p>

            {{-- 対象（docs/03 §13）：市場（複数可）か銘柄セット。初期値は前回実行したときの対象 --}}
            <fieldset class="mt-5" data-target>
                <legend class="{{ $label }}">対象 <span class="text-red-600">*</span></legend>
                <div class="mt-2 space-y-3 text-sm">
                    <div class="flex flex-wrap items-center gap-x-5 gap-y-2">
                        <label class="flex items-center gap-2 font-medium"><input type="radio" name="target_type" value="markets" @checked($target['type'] === 'markets') class="h-4 w-4" data-target-type>市場</label>
                        @foreach (\App\Models\SimulationCondition::MARKETS as $code => $marketName)
                            <label class="flex items-center gap-1.5"><input type="checkbox" name="markets[]" value="{{ $code }}" @checked(in_array($code, $target['markets'], true)) class="h-4 w-4" data-target-market>{{ $marketName }}</label>
                        @endforeach
                    </div>
                    <div class="flex flex-wrap items-center gap-x-5 gap-y-2">
                        <label class="flex items-center gap-2 font-medium"><input type="radio" name="target_type" value="set" @checked($target['type'] === 'set') class="h-4 w-4" data-target-type @disabled($stockSets->isEmpty())>銘柄セット</label>
                        <select name="stock_set_id" class="rounded-md border border-slate-300 px-3 py-1.5" data-target-set @disabled($stockSets->isEmpty())>
                            @forelse ($stockSets as $set)
                                <option value="{{ $set->id }}" @selected((int) $target['set_id'] === $set->id)>{{ $set->name }}（{{ number_format($set->stock_count) }} 件）</option>
                            @empty
                                <option value="">登録された銘柄セットはありません（データ管理画面で作れます）</option>
                            @endforelse
                        </select>
                    </div>
                </div>
                <p class="mt-1 text-xs text-slate-500">市場のうち、プライム・スタンダード・グロースは普通株だけ、「その他」は ETF・REIT など全部が対象です。銘柄セットを選ぶと、セットの銘柄だけが対象になります（市場では絞りません）。</p>
                <x-field-error name="markets" />
                <x-field-error name="stock_set_id" />
            </fieldset>

            <div class="mt-6 flex flex-wrap items-center gap-3">
                <button type="submit" data-run-button
                        @disabled($fetchRunning || $active || $conditions->isEmpty())
                        class="rounded-md bg-slate-900 px-5 py-2.5 text-sm font-medium text-white hover:bg-slate-700 disabled:cursor-not-allowed disabled:bg-slate-300">
                    実行
                </button>
                <p class="text-sm text-slate-600 {{ $active ? '' : 'hidden' }}" data-active-note>実行中のバックテストがあります。終わってから実行してください。</p>
            </div>
        </form>

        {{-- 実行状況 --}}
        <section class="rounded-lg border border-slate-200 bg-white p-6 {{ $runStatus ? '' : 'hidden' }}" data-run-panel>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-lg font-bold text-slate-900">実行状況</h2>
                    <p class="mt-1 text-sm text-slate-600"><span data-run-field="condition_name">{{ $runStatus['condition_name'] ?? '' }}</span>（<span data-run-field="period">{{ $runStatus['period'] ?? '' }}</span>）</p>
                </div>
                <div class="flex items-center gap-3">
                    @include('backtests._status_badge', ['status' => $runStatus['status'] ?? 'none', 'label' => $runStatus['status_label'] ?? '', 'id' => 'run-status-badge'])
                    <button type="button" data-cancel-button
                            class="rounded-md border border-red-300 bg-white px-4 py-2 text-sm font-medium text-red-700 hover:bg-red-50 disabled:cursor-not-allowed disabled:opacity-50 {{ $active ? '' : 'hidden' }}">
                        中止
                    </button>
                </div>
            </div>
            <p class="mt-4 text-sm text-slate-700" data-progress-text></p>
            <div class="mt-2 h-2 overflow-hidden rounded-full bg-slate-100" role="progressbar" aria-label="バックテストの進捗">
                <div class="h-full bg-blue-600 transition-all" style="width: 0%" data-progress-bar></div>
            </div>
            <p class="mt-3 hidden text-sm text-amber-800" data-waiting-note>
                実行が始まりません。キューワーカー（<code>./vendor/bin/sail artisan queue:work --tries=1</code>）が起動しているか確認してください。
            </p>
            <p class="mt-3 hidden text-sm text-red-700" data-cancel-note>中止しています… 判断日の区切りで停止します。</p>
            <p class="mt-3 hidden text-sm text-red-700" data-error-text></p>
            <p class="mt-3 hidden text-sm text-red-700" data-poll-error>状況を取得できません。再試行しています…</p>
            <a href="#" class="mt-4 hidden rounded-md bg-slate-900 px-5 py-2.5 text-sm font-medium text-white hover:bg-slate-700" data-result-link>結果を見る</a>
        </section>
    </div>

    <x-confirm-modal id="cancel-modal" title="バックテストを中止しますか？" confirm-label="中止する" cancel-label="続ける">
        途中までの結果は保存しません。もう一度実行すると最初から計算します。
    </x-confirm-modal>
@endsection

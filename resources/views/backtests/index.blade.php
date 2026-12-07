@extends('layouts.app')

@section('title', 'バックテスト結果')
@section('heading', 'バックテスト結果')

@section('content')
    <section class="rounded-lg border border-slate-200 bg-white p-4">
        <p class="text-xs text-slate-500">
            見出しを押すと並び替えます（もう一度押すと逆順）。利回りは「累積損益 ÷ 使ったお金」です。初期表示では ★ お気に入りを上にまとめて、新しい順に並べます。
            結果は将来の利益を保証するものではありません（手数料・税金・配当は含みません）。中止・失敗した実行は結果を保存しないため、詳細は開けません。
        </p>
        <div class="mt-3 flex flex-wrap items-end justify-between gap-3">
            <form method="GET" action="{{ route('backtests.index') }}" class="flex flex-wrap items-end gap-2 text-sm">
                @if ($sort !== null)
                    <input type="hidden" name="sort" value="{{ $sort }}">
                    <input type="hidden" name="dir" value="{{ $dir }}">
                @endif
                <label>
                    <span class="block text-slate-500">売買ルール名・対象</span>
                    <input type="search" name="q" value="{{ $q }}" class="mt-1 rounded-md border border-slate-300 px-3 py-1.5" placeholder="例：T3MR">
                </label>
                <button type="submit" class="rounded-md bg-slate-900 px-3 py-1.5 font-medium text-white hover:bg-slate-700">検索</button>
                @if ($q !== '' || $sort !== null)
                    <a href="{{ route('backtests.index') }}" class="rounded-md px-3 py-1.5 text-slate-600 hover:bg-slate-100">検索・並び替えを解除</a>
                @endif
            </form>
            <x-bulk-delete id="runs-bulk" :action="route('backtests.bulk-destroy')" noun="結果">
                売買イベントと CSV も一緒に消え、元に戻せません。待機中・実行中の結果は選べません。
            </x-bulk-delete>
        </div>
        <p class="mt-2 text-sm text-slate-600">{{ number_format($runs->total()) }} 件</p>
        @include('backtests._runs_table', ['runs' => $runs, 'showCondition' => true, 'sortable' => true, 'selectable' => true])
        <div class="mt-4">{{ $runs->links() }}</div>
    </section>
@endsection

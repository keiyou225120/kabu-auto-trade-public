@extends('layouts.app')

@section('title', $condition->name)
@section('heading', $condition->name)

@section('content')
    <div class="mb-6 flex flex-wrap gap-2">
        <a href="{{ route('backtests.create', ['condition_id' => $condition->id]) }}" class="rounded-md bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">この売買ルールでバックテスト</a>
        <a href="{{ route('conditions.edit', $condition) }}" class="rounded-md border border-slate-300 bg-white px-4 py-2 text-sm text-slate-700 hover:bg-slate-50">編集</a>
        <a href="{{ route('conditions.create', ['copy_from' => $condition->id]) }}" class="rounded-md border border-slate-300 bg-white px-4 py-2 text-sm text-slate-700 hover:bg-slate-50">複製</a>
        <button type="button" class="rounded-md border border-red-300 bg-white px-4 py-2 text-sm text-red-700 hover:bg-red-50"
                data-delete-url="{{ route('conditions.destroy', $condition) }}" data-delete-name="{{ $condition->name }}">削除</button>
        <a href="{{ route('conditions.index') }}" class="rounded-md px-4 py-2 text-sm text-slate-600 hover:bg-slate-100">一覧へ戻る</a>
    </div>

    <div class="space-y-6">
        @include('conditions._details', ['condition' => $condition])

        <section class="rounded-lg border border-slate-200 bg-white p-6">
            <h2 class="text-lg font-bold text-slate-900">この売買ルールのバックテスト結果（直近 10 件）</h2>
            @include('backtests._runs_table', ['runs' => $runs, 'showCondition' => false])
        </section>
    </div>

    @include('conditions._delete')
@endsection

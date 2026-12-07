{{-- 銘柄セット一覧（docs/04 §17）。データ管理画面から入る --}}
@extends('layouts.app')

@section('title', '銘柄セット')
@section('heading', '銘柄セット')

@section('content')
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <a href="{{ route('dashboard') }}" class="rounded-md border border-slate-300 bg-white px-3 py-1.5 text-sm text-slate-700 hover:bg-slate-50">← データ管理へ戻る</a>
        <a href="{{ route('stock-sets.create') }}" class="rounded-md bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">＋ 新しく作る</a>
    </div>

    <div class="mb-3 flex flex-wrap items-end justify-between gap-3">
        <form method="GET" action="{{ route('stock-sets.index') }}" class="flex flex-wrap items-end gap-2 text-sm">
            @if ($sort !== null)
                <input type="hidden" name="sort" value="{{ $sort }}">
                <input type="hidden" name="dir" value="{{ request('dir', 'desc') }}">
            @endif
            <label>
                <span class="block text-slate-500">名前</span>
                <input type="search" name="q" value="{{ $q }}" class="mt-1 rounded-md border border-slate-300 bg-white px-3 py-1.5">
            </label>
            <button type="submit" class="rounded-md bg-slate-900 px-3 py-1.5 font-medium text-white hover:bg-slate-700">検索</button>
            @if ($q !== '' || $sort !== null)
                <a href="{{ route('stock-sets.index') }}" class="rounded-md px-3 py-1.5 text-slate-600 hover:bg-slate-100">検索・並び替えを解除</a>
            @endif
        </form>
        <x-bulk-delete id="sets-bulk" :action="route('stock-sets.bulk-destroy')" noun="銘柄セット">過去のバックテスト結果は残ります。</x-bulk-delete>
    </div>

    @if ($sets->isEmpty())
        <div class="rounded-lg border border-slate-200 bg-white p-6 text-sm text-slate-600">
            {{ $q !== '' ? '名前に「'.$q.'」を含む銘柄セットはありません。' : 'まだ銘柄セットがありません。「新しく作る」から、バックテストの対象にする銘柄を選んで登録してください。' }}
        </div>
    @else
        <p class="mb-2 text-sm text-slate-600">{{ number_format($sets->total()) }} 件（見出しを押すと並び替えます）</p>
        <div class="overflow-x-auto rounded-lg border border-slate-200 bg-white">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-slate-200 bg-slate-50 whitespace-nowrap text-slate-500">
                    <tr>
                        <th class="px-3 py-3"><span class="sr-only">選択</span></th>
                        <th class="px-4 py-3 font-medium"><x-sort-link key="name" label="名前" /></th>
                        <th class="px-4 py-3 text-right font-medium"><x-sort-link key="stock_count" label="銘柄数" /></th>
                        <th class="px-4 py-3 font-medium"><x-sort-link key="method" label="作り方" /></th>
                        <th class="px-4 py-3 font-medium">メモ</th>
                        <th class="px-4 py-3 font-medium"><x-sort-link key="created_at" label="作った日時" /></th>
                        <th class="px-4 py-3"><span class="sr-only">操作</span></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($sets as $set)
                        <tr>
                            <td class="px-3 py-3">
                                <input type="checkbox" name="ids[]" value="{{ $set->id }}" form="sets-bulk-form" data-bulk-item class="rounded border-slate-300" aria-label="{{ $set->name }} を選ぶ">
                            </td>
                            <td class="px-4 py-3 font-medium text-slate-900"><a href="{{ route('stock-sets.show', $set) }}" class="hover:underline">{{ $set->name }}</a></td>
                            <td class="px-4 py-3 text-right">{{ number_format($set->stock_count) }}</td>
                            <td class="px-4 py-3 whitespace-nowrap">{{ $set->methodLabel() }}</td>
                            <td class="px-4 py-3 text-slate-600">{{ \Illuminate\Support\Str::limit((string) $set->memo, 40) }}</td>
                            <td class="px-4 py-3 whitespace-nowrap">{{ $set->created_at->format('Y-m-d H:i') }}</td>
                            <td class="px-4 py-3 whitespace-nowrap text-right">
                                <a href="{{ route('stock-sets.show', $set) }}" class="rounded-md px-2 py-1 text-slate-700 hover:bg-slate-100">詳細</a>
                                <a href="{{ route('stock-sets.create', ['copy_from' => $set->id]) }}" class="rounded-md px-2 py-1 text-slate-700 hover:bg-slate-100">複製</a>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $sets->links() }}</div>
    @endif
@endsection

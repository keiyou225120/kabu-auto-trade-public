@extends('layouts.app')

@section('title', '売買ルール')
@section('heading', '売買ルール')

@section('content')
    <div class="mb-4 flex justify-end">
        <a href="{{ route('conditions.create') }}" class="rounded-md bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">＋ 新規登録</a>
    </div>

    <div class="mb-3 flex flex-wrap items-end justify-between gap-3">
        <form method="GET" action="{{ route('conditions.index') }}" class="flex flex-wrap items-end gap-2 text-sm">
            @if ($sort !== null)
                <input type="hidden" name="sort" value="{{ $sort }}">
                <input type="hidden" name="dir" value="{{ request('dir', 'desc') }}">
            @endif
            <label>
                <span class="block text-slate-500">売買ルール名</span>
                <input type="search" name="q" value="{{ $q }}" class="mt-1 rounded-md border border-slate-300 bg-white px-3 py-1.5" placeholder="例：T3MR">
            </label>
            <button type="submit" class="rounded-md bg-slate-900 px-3 py-1.5 font-medium text-white hover:bg-slate-700">検索</button>
            @if ($q !== '' || $sort !== null)
                <a href="{{ route('conditions.index') }}" class="rounded-md px-3 py-1.5 text-slate-600 hover:bg-slate-100">検索・並び替えを解除</a>
            @endif
        </form>
        <x-bulk-delete id="conditions-bulk" :action="route('conditions.bulk-destroy')" noun="売買ルール">過去のバックテスト結果は残ります。</x-bulk-delete>
    </div>

    @if ($conditions->isEmpty())
        <div class="rounded-lg border border-slate-200 bg-white p-6 text-sm text-slate-600">
            {{ $q !== '' ? '売買ルール名に「'.$q.'」を含む売買ルールはありません。' : 'まだ売買ルールがありません。「新規登録」から、バックテストで使う売買条件を登録してください。' }}
        </div>
    @else
        <p class="mb-2 text-sm text-slate-600">{{ number_format($conditions->total()) }} 件（見出しを押すと並び替えます。もう一度押すと逆順）</p>
        <div class="overflow-x-auto rounded-lg border border-slate-200 bg-white">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-slate-200 bg-slate-50 whitespace-nowrap text-slate-500">
                    <tr>
                        <th class="px-3 py-3"><span class="sr-only">選択</span></th>
                        <th class="px-4 py-3 font-medium"><x-sort-link key="name" label="売買ルール名" /></th>
                        <th class="px-4 py-3 text-right font-medium"><x-sort-link key="capital" label="運用金額" /></th>
                        <th class="px-4 py-3 text-right font-medium"><x-sort-link key="target_holdings" label="目標保有銘柄数" /></th>
                        <th class="px-4 py-3 font-medium"><x-sort-link key="buy_mas" label="買い MA" /></th>
                        <th class="px-4 py-3 font-medium"><x-sort-link key="sell_groups" label="売りの使用グループ" /></th>
                        <th class="px-4 py-3 font-medium"><x-sort-link key="updated_at" label="更新日時" /></th>
                        <th class="px-4 py-3"><span class="sr-only">操作</span></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($conditions as $condition)
                        <tr>
                            <td class="px-3 py-3">
                                <input type="checkbox" name="ids[]" value="{{ $condition->id }}" form="conditions-bulk-form" data-bulk-item
                                       class="rounded border-slate-300" aria-label="{{ $condition->name }} を選ぶ">
                            </td>
                            <td class="px-4 py-3 font-medium text-slate-900">
                                <a href="{{ route('conditions.show', $condition) }}" class="hover:underline">{{ $condition->name }}</a>
                            </td>
                            <td class="px-4 py-3 text-right whitespace-nowrap">{{ number_format($condition->capital) }} 円</td>
                            <td class="px-4 py-3 text-right">{{ number_format($condition->target_holdings) }}</td>
                            <td class="px-4 py-3">{{ $condition->buyMaLabel() }}</td>
                            <td class="px-4 py-3">{{ $condition->sellGroupsLabel() }}</td>
                            <td class="px-4 py-3 whitespace-nowrap">{{ $condition->updated_at->format('Y-m-d H:i') }}</td>
                            <td class="px-4 py-3 whitespace-nowrap text-right">
                                <a href="{{ route('conditions.show', $condition) }}" class="rounded-md px-2 py-1 text-slate-700 hover:bg-slate-100">詳細</a>
                                <a href="{{ route('conditions.edit', $condition) }}" class="rounded-md px-2 py-1 text-slate-700 hover:bg-slate-100">編集</a>
                                <a href="{{ route('conditions.create', ['copy_from' => $condition->id]) }}" class="rounded-md px-2 py-1 text-slate-700 hover:bg-slate-100">複製</a>
                                <button type="button" class="rounded-md px-2 py-1 text-red-600 hover:bg-red-50"
                                        data-delete-url="{{ route('conditions.destroy', $condition) }}" data-delete-name="{{ $condition->name }}">削除</button>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $conditions->links() }}</div>
    @endif

    @include('conditions._delete')
@endsection

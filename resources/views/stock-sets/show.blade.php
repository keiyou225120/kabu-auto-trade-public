{{-- 銘柄セットの詳細（docs/04 §17）。中の銘柄は変えられない。名前とメモだけ変えられる --}}
@extends('layouts.app')

@section('title', $set->name)
@section('heading', '銘柄セット：'.$set->name)

@section('content')
    <div class="space-y-6">
        <div class="flex flex-wrap items-center gap-2 text-sm">
            <a href="{{ route('stock-sets.index') }}" class="rounded-md border border-slate-300 bg-white px-3 py-1.5 text-slate-700 hover:bg-slate-50">← 銘柄セット一覧へ</a>
            <a href="{{ route('stock-sets.create', ['copy_from' => $set->id]) }}" class="rounded-md border border-slate-300 bg-white px-3 py-1.5 text-slate-700 hover:bg-slate-50">複製して別のセットを作る</a>
            <form method="POST" action="{{ route('stock-sets.destroy', $set) }}" data-confirm-delete>
                @csrf
                @method('DELETE')
                <button type="button" class="rounded-md px-3 py-1.5 text-red-600 hover:bg-red-50" data-open-delete>削除</button>
            </form>
        </div>

        <section class="rounded-lg border border-slate-200 bg-white p-6">
            <dl class="grid grid-cols-1 gap-x-6 gap-y-2 text-sm sm:grid-cols-3">
                <div><dt class="text-slate-500">銘柄数</dt><dd class="font-medium">{{ number_format($set->stock_count) }}</dd></div>
                <div><dt class="text-slate-500">作り方</dt><dd>{{ $set->methodLabel() }}</dd></div>
                <div><dt class="text-slate-500">作った日時</dt><dd>{{ $set->created_at->format('Y-m-d H:i') }}</dd></div>
            </dl>
            <form method="POST" action="{{ route('stock-sets.update', $set) }}" class="mt-4 grid gap-3 sm:grid-cols-2">
                @csrf
                @method('PUT')
                <label class="text-sm">
                    <span class="block text-slate-500">名前</span>
                    <input name="name" value="{{ old('name', $set->name) }}" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-1.5">
                    <x-field-error name="name" />
                </label>
                <label class="text-sm sm:col-span-2">
                    <span class="block text-slate-500">メモ（作り方の記録を含む）</span>
                    <textarea name="memo" rows="5" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-1.5">{{ old('memo', $set->memo) }}</textarea>
                    <x-field-error name="memo" />
                </label>
                <div><button type="submit" class="rounded-md bg-slate-900 px-3 py-1.5 text-sm font-medium text-white hover:bg-slate-700">名前とメモを保存</button></div>
            </form>
            <p class="mt-2 text-xs text-slate-500">中の銘柄はあとから変えられません（過去のバックテスト結果と食い違わないように）。変えたいときは「複製して別のセットを作る」を使ってください。</p>
        </section>

        <section class="rounded-lg border border-slate-200 bg-white p-6">
            <h2 class="text-lg font-bold text-slate-900">入っている銘柄</h2>
            <div class="mt-3 max-h-[36rem] overflow-auto">
                <table class="w-full text-left text-sm">
                    <thead class="sticky top-0 border-b border-slate-200 bg-white whitespace-nowrap text-slate-500">
                        <tr><th class="px-2 py-2 font-medium">コード</th><th class="px-2 py-2 font-medium">名前</th><th class="px-2 py-2 font-medium">市場</th><th class="px-2 py-2 font-medium">業種</th></tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($stocks as $stock)
                            <tr>
                                <td class="px-2 py-1.5">{{ substr($stock->code, 0, 4) }}</td>
                                <td class="px-2 py-1.5">{{ $stock->name }}</td>
                                <td class="px-2 py-1.5 whitespace-nowrap">{{ $markets[$stock->market_code] ?? $stock->market_name }}</td>
                                <td class="px-2 py-1.5 whitespace-nowrap">{{ \App\Models\Stock::SECTOR33[$stock->sector33_code] ?? '' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <x-confirm-modal id="set-delete-modal" title="銘柄セットを削除しますか？" confirm-label="削除する">
        銘柄セット「{{ $set->name }}」を削除します。過去のバックテスト結果は残ります。よろしいですか？
    </x-confirm-modal>
    @push('scripts')
        @vite('resources/js/stock-set.js')
    @endpush
@endsection

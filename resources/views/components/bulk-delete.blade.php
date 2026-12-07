{{--
    一覧の一括削除（2026-11-06）。チェックボックス・「表示中をすべて選ぶ」「選択を解除」・削除ボタン・確認モーダルをまとめる。
    各行のチェックボックスは <input type="checkbox" name="ids[]" value="ID" form="{{ $id }}-form" data-bulk-item> と書く
    （form 属性でこのフォームに属させるので、表の中に置いてもよい）。動きは resources/js/bulk-delete.js
    使い方：<x-bulk-delete id="conditions-bulk" :action="route('conditions.bulk-destroy')" noun="売買ルール">補足の説明</x-bulk-delete>
--}}
@props(['id', 'action', 'noun'])

<div class="flex flex-wrap items-center gap-2 text-sm" data-bulk="{{ $id }}">
    <button type="button" class="rounded-md border border-slate-300 px-3 py-1.5 text-slate-700 hover:bg-slate-50" data-bulk-all>表示中をすべて選ぶ</button>
    <button type="button" class="rounded-md border border-slate-300 px-3 py-1.5 text-slate-700 hover:bg-slate-50" data-bulk-none>選択を解除</button>
    <button type="button" class="rounded-md bg-red-600 px-3 py-1.5 font-medium text-white hover:bg-red-700 disabled:cursor-not-allowed disabled:opacity-40" data-bulk-delete disabled>
        選んだ <span data-bulk-count>0</span> 件を削除
    </button>
</div>

<form id="{{ $id }}-form" method="POST" action="{{ $action }}" class="hidden" data-bulk-form="{{ $id }}">
    @csrf
    @method('DELETE')
</form>

<x-confirm-modal :id="$id.'-modal'" :title="'選んだ'.$noun.'を削除しますか？'" confirm-label="削除する">
    {{ $noun }} <span class="font-bold" data-bulk-modal-count>0</span> 件を削除します。{{ $slot }}よろしいですか？
</x-confirm-modal>

@once
    @push('scripts')
        @vite('resources/js/bulk-delete.js')
    @endpush
@endonce

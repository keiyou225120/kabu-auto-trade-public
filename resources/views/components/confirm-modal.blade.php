{{--
    画面内の確認モーダル（ブラウザ標準の confirm() は使わない：docs/04 §4）。
    HTML 標準の <dialog> を使う。JS で showModal() を呼ぶと開き、ボタンを押すと閉じて
    dialog.returnValue に押したボタンの value（'confirm' か 'cancel'）が入る。Esc キーでも閉じる。

    使い方：
    <x-confirm-modal id="cancel-modal" title="取得を中止しますか？" confirm-label="中止する">本文</x-confirm-modal>
--}}
@props(['id', 'title', 'confirmLabel' => 'OK', 'cancelLabel' => 'キャンセル'])

<dialog id="{{ $id }}" aria-labelledby="{{ $id }}-title"
        class="m-auto w-full max-w-md rounded-lg border border-slate-200 bg-white p-0 text-slate-800 shadow-xl backdrop:bg-slate-900/40">
    <form method="dialog" class="p-6">
        <h2 id="{{ $id }}-title" class="text-lg font-bold text-slate-900">{{ $title }}</h2>
        <div class="mt-3 text-sm leading-relaxed text-slate-600">{{ $slot }}</div>
        <div class="mt-6 flex justify-end gap-2">
            <button type="submit" value="cancel" autofocus
                    class="rounded-md border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">
                {{ $cancelLabel }}
            </button>
            <button type="submit" value="confirm"
                    class="rounded-md bg-red-600 px-4 py-2 text-sm font-medium text-white hover:bg-red-700">
                {{ $confirmLabel }}
            </button>
        </div>
    </form>
</dialog>

{{--
    条件の削除（確認モーダル＋送信用フォーム）。一覧と詳細の両方で使う。
    削除ボタン側に data-delete-url と data-delete-name を付けると、
    resources/js/conditions.js がモーダルを開き、「削除する」でこのフォームを送信する。
--}}
<form method="POST" data-delete-form class="hidden">
    @csrf
    @method('DELETE')
</form>

<x-confirm-modal id="delete-modal" title="売買ルールを削除しますか？" confirm-label="削除する">
    売買ルール「<span class="font-bold" data-delete-name></span>」を削除します。過去のバックテスト結果は残ります。よろしいですか？
</x-confirm-modal>

@push('scripts')
    @vite('resources/js/conditions.js')
@endpush

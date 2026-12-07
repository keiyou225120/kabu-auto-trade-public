{{-- お気に入りの切り替えボタン（★＝お気に入り、☆＝なし）。押すと同じ画面に戻る --}}
<form method="POST" action="{{ route('backtests.favorite', $run) }}" class="inline">
    @csrf
    <button type="submit"
            class="rounded-md px-1.5 py-0.5 text-lg leading-none {{ $run->is_favorite ? 'text-amber-500 hover:text-amber-600' : 'text-slate-300 hover:text-amber-500' }}"
            title="{{ $run->is_favorite ? 'お気に入りを外す' : 'お気に入りにする' }}"
            aria-label="{{ $run->is_favorite ? 'お気に入りを外す' : 'お気に入りにする' }}"
            aria-pressed="{{ $run->is_favorite ? 'true' : 'false' }}">{{ $run->is_favorite ? '★' : '☆' }}</button>
</form>

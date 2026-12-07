{{-- 実行状態のラベル。data-status の値で色が変わる（JS は data-status と文字を書き換えるだけでよい） --}}
<span data-status="{{ $status }}"
      class="inline-block rounded-full px-2.5 py-0.5 text-xs font-medium
             bg-slate-100 text-slate-700
             data-[status=queued]:bg-amber-100 data-[status=queued]:text-amber-800
             data-[status=running]:bg-blue-100 data-[status=running]:text-blue-800
             data-[status=completed]:bg-green-100 data-[status=completed]:text-green-800
             data-[status=failed]:bg-red-100 data-[status=failed]:text-red-800"
      @isset($id) id="{{ $id }}" @endisset>{{ $label }}</span>

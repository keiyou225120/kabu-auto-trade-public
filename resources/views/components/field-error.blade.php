{{-- 項目の下に出す入力エラー（赤字）。name はドット区切り（例：buy_mas.0.period） --}}
@props(['name'])

@error($name)
    <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
@enderror

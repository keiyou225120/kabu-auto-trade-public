{{-- お知らせ（docs/06 §7）。アプリの中だけに出す。新しい順 --}}
@extends('layouts.app')

@section('title', 'お知らせ')
@section('heading', 'お知らせ')

@section('content')
    @php
        // 自動運用の画面で使う書式
        $pct = fn ($v, $d = 2) => $v === null ? '—' : ($v > 0 ? '+' : ($v < 0 ? '−' : '')).number_format(abs($v), $d).'%';
        $pt = fn ($v) => $v === null ? '—' : ($v > 0 ? '+' : ($v < 0 ? '−' : '')).number_format(abs($v), 2);
        $cls = fn ($v) => $v === null ? 'text-slate-500' : ($v > 0 ? 'text-red-700' : ($v < 0 ? 'text-blue-700' : 'text-slate-700'));
        $card = 'rounded-lg border border-slate-200 bg-white p-6';
        $th = 'px-2 py-2 font-medium';
        $td = 'px-2 py-1.5';
        $levelClass = ['info' => 'border-slate-300 bg-slate-50 text-slate-800', 'warn' => 'border-amber-300 bg-amber-50 text-amber-900', 'danger' => 'border-red-300 bg-red-50 text-red-800'];
        $kindLabel = ['live' => '本番', 'replay' => '確かめ（過去の日付）', 'trial' => '試し（作り物の証券会社）'];
    @endphp
    @php use App\Models\Notification; @endphp
    <div class="space-y-4">
        <div class="flex justify-end">
            <form method="POST" action="{{ route('trading.notifications.read-all') }}">
                @csrf
                <button type="submit" class="rounded-md border border-slate-300 bg-white px-3 py-1.5 text-sm text-slate-700 hover:bg-slate-50">全部読んだ</button>
            </form>
        </div>

        @forelse ($notifications as $n)
            <div class="rounded-lg border p-4 text-sm {{ $levelClass[$n->level] }} {{ $n->read_at ? 'opacity-60' : '' }}">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div>
                        <p class="text-xs">
                            <span class="font-bold">{{ Notification::LEVEL_LABELS[$n->level] }}</span>
                            ・{{ $n->created_at->format('Y/m/d H:i') }}
                            @if ($n->date)・{{ \App\Support\Format::date($n->date) }} の分@endif
                            @if ($n->portfolio && $n->portfolio->kind !== 'live')・{{ $kindLabel[$n->portfolio->kind] }}@endif
                        </p>
                        <p class="mt-1 font-bold">{{ $n->title }}</p>
                        @if ($n->body)<p class="mt-1 whitespace-pre-line">{{ $n->body }}</p>@endif
                    </div>
                    @unless ($n->read_at)
                        <form method="POST" action="{{ route('trading.notifications.read', $n) }}">
                            @csrf
                            <button type="submit" class="rounded-md border border-current px-2 py-1 text-xs hover:bg-white/50">読んだ</button>
                        </form>
                    @endunless
                </div>
            </div>
        @empty
            <p class="text-sm text-slate-600">お知らせはありません。</p>
        @endforelse

        {{ $notifications->links() }}
    </div>
@endsection

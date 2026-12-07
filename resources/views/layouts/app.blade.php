<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', config('app.name')) | {{ config('app.name') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    {{-- 画面ごとの JS（@push('scripts') で追加する） --}}
    @stack('scripts')
</head>
<body class="min-h-screen bg-slate-50 font-sans text-slate-800 antialiased">
    @php
        $navItems = [
            ['label' => '自動運用', 'href' => url('/'), 'active' => request()->is('/') || request()->is('trading*')],
            ['label' => 'データ管理', 'href' => url('/data'), 'active' => request()->is('data') || request()->is('stock-sets*')],
            ['label' => '売買ルール', 'href' => url('/conditions'), 'active' => request()->is('conditions*')],
            ['label' => 'バックテスト実行', 'href' => url('/backtests/create'), 'active' => request()->is('backtests/create')],
            ['label' => 'バックテスト結果', 'href' => url('/backtests'), 'active' => request()->is('backtests') || (request()->is('backtests/*') && ! request()->is('backtests/create'))],
        ];
    @endphp

    <header class="border-b border-slate-200 bg-white">
        <div class="mx-auto flex max-w-6xl flex-wrap items-center gap-x-8 gap-y-2 px-4 py-3">
            <a href="{{ url('/') }}" class="text-lg font-bold text-slate-900">{{ config('app.name') }}</a>
            <nav class="flex flex-wrap gap-1 text-sm" aria-label="メインナビゲーション">
                @foreach ($navItems as $item)
                    <a href="{{ $item['href'] }}"
                       @if ($item['active']) aria-current="page" @endif
                       class="rounded-md px-3 py-2 font-medium {{ $item['active'] ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-100' }}">
                        {{ $item['label'] }}
                    </a>
                @endforeach
            </nav>
            @php $unread = rescue(fn () => \App\Models\Notification::unread()->count(), 0, false); @endphp
            <a href="{{ route('trading.notifications') }}" class="ml-auto rounded-md px-3 py-2 text-sm font-medium {{ $unread > 0 ? 'bg-amber-100 text-amber-900 hover:bg-amber-200' : 'text-slate-500 hover:bg-slate-100' }}">
                お知らせ{{ $unread > 0 ? '（未読 '.$unread.'）' : '' }}
            </a>
        </div>
    </header>

    <main class="mx-auto max-w-6xl px-4 py-8">
        <h1 class="mb-6 text-2xl font-bold text-slate-900">@yield('heading')</h1>
        {{-- 保存・削除などの完了メッセージ（リダイレクト先で 1 回だけ表示する） --}}
        @if (session('success'))
            <div class="mb-6 rounded-lg border border-green-300 bg-green-50 p-4 text-sm text-green-800" role="status">{{ session('success') }}</div>
        @endif
        @if (session('error'))
            <div class="mb-6 rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900" role="alert">{{ session('error') }}</div>
        @endif
        @yield('content')
    </main>
</body>
</html>

{{--
    データ管理（株価データの取得と銘柄セットへの入口。2026-11-07 にダッシュボードから改名）。docs/01 §8・§10、04 §3。

    最初の表示はサーバーで組み立て、取得中は resources/js/dashboard.js が
    /fetch/status をポーリングして書き換える。
      - data-field="counts.done" … $status の同じ場所の値で JS が文字を書き換える
      - data-format="number"     … 3 桁区切りで表示する
      - id 付きの要素            … 表示・非表示や中身の作り直しを JS が行う
--}}
@extends('layouts.app')

@section('title', 'データ管理')
@section('heading', 'データ管理')

@php
    $run = $status['run'];
    $isRunning = $run['is_running'] ?? false;
    $dash = '-';
@endphp

@push('scripts')
    @vite('resources/js/dashboard.js')
@endpush

@section('content')
    {{-- JS が最初の状態として読む。@json は HTML に埋め込んでも安全な形に変換する --}}
    <script type="application/json" id="dashboard-status">@json($status)</script>

    <div class="space-y-6"
         data-dashboard
         data-status-url="{{ route('fetch.status') }}"
         data-start-url="{{ route('fetch.start') }}"
         data-cancel-url="{{ route('fetch.cancel') }}">

        @unless ($status['api_key_configured'])
            <div class="rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900" role="alert">
                <p class="font-bold">API キーが未設定です</p>
                <p class="mt-1"><code>.env</code> の <code>JQUANTS_API_KEY</code> を設定してから、アプリを再起動してください。設定するまでデータ取得は開始できません。</p>
            </div>
        @endunless

        {{-- 操作の結果（開始できない理由など）。JS が表示する --}}
        <div id="dashboard-message" class="hidden rounded-lg border border-red-300 bg-red-50 p-4 text-sm text-red-800" role="alert"></div>

        {{-- 1. 取得状況サマリー --}}
        <section aria-labelledby="summary-heading">
            <h2 id="summary-heading" class="mb-3 text-lg font-bold text-slate-900">取得状況</h2>
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <div class="rounded-lg border border-slate-200 bg-white p-4">
                    <p class="text-sm text-slate-500">取得可能期間</p>
                    <p class="mt-1 font-bold text-slate-900">
                        <span class="whitespace-nowrap" data-field="range.from">{{ $status['range']['from'] }}</span>
                        〜
                        <span class="whitespace-nowrap" data-field="range.to">{{ $status['range']['to'] }}</span>
                    </p>
                    <p id="range-estimated" class="mt-1 text-xs text-slate-500 {{ $status['range']['estimated'] ? '' : 'hidden' }}">
                        （見込み。取得の実行時に確定します）
                    </p>
                </div>
                <div class="rounded-lg border border-slate-200 bg-white p-4">
                    <p class="text-sm text-slate-500">取得済み営業日数</p>
                    <p class="mt-1 text-2xl font-bold text-slate-900"><span data-field="counts.done" data-format="number">{{ number_format($status['counts']['done']) }}</span> 日</p>
                </div>
                <div class="rounded-lg border border-slate-200 bg-white p-4">
                    <p class="text-sm text-slate-500">未取得営業日数</p>
                    <p class="mt-1 text-2xl font-bold text-slate-900"><span data-field="counts.unfetched" data-format="number">{{ number_format($status['counts']['unfetched']) }}</span> 日</p>
                </div>
                <div class="rounded-lg border border-slate-200 bg-white p-4">
                    <p class="text-sm text-slate-500">失敗日数</p>
                    <p class="mt-1 text-2xl font-bold text-slate-900"><span data-field="counts.failed" data-format="number">{{ number_format($status['counts']['failed']) }}</span> 日</p>
                </div>
            </div>
            <p class="mt-2 text-xs text-slate-500">休場日は数えません。前回の取得より後に取得可能になった営業日は、次に取得を実行したときに数えます。</p>
        </section>

        {{-- 2. 最新状況 ＋ 3. 操作 --}}
        <section aria-labelledby="latest-heading" class="rounded-lg border border-slate-200 bg-white p-6">
            <h2 id="latest-heading" class="sr-only">最新状況と操作</h2>
            <dl class="grid gap-4 sm:grid-cols-2">
                <div>
                    <dt class="text-sm text-slate-500">最終取得成功日</dt>
                    <dd class="mt-1 font-bold text-slate-900" data-field="last_success_date">{{ $status['last_success_date'] ?? $dash }}</dd>
                </div>
                <div>
                    <dt class="text-sm text-slate-500">処理状態</dt>
                    <dd class="mt-1">
                        {{-- data-status の値に応じて色が変わる（Tailwind の data-[...] 指定） --}}
                        <span id="run-status-badge" data-status="{{ $run['status'] ?? 'none' }}"
                              class="inline-block rounded-full px-3 py-1 text-sm font-medium
                                     bg-slate-100 text-slate-700
                                     data-[status=running]:bg-blue-100 data-[status=running]:text-blue-800
                                     data-[status=completed]:bg-green-100 data-[status=completed]:text-green-800
                                     data-[status=partial_failed]:bg-amber-100 data-[status=partial_failed]:text-amber-800
                                     data-[status=failed]:bg-red-100 data-[status=failed]:text-red-800">
                            {{ $run['status_label'] ?? '未実行' }}
                        </span>
                    </dd>
                </div>
            </dl>

            <div class="mt-6 flex flex-wrap items-center gap-4">
                <button type="button" id="start-button"
                        @disabled(! $status['api_key_configured'] || $status['busy_reason'])
                        class="rounded-md bg-slate-900 px-5 py-2.5 text-sm font-medium text-white hover:bg-slate-700 disabled:cursor-not-allowed disabled:bg-slate-300">
                    未取得データを取得
                </button>
                {{-- 開始できない理由（バックテスト実行中など）。取得中は下の進捗で分かるので出さない --}}
                <p id="busy-reason" class="text-sm text-slate-600 {{ $status['busy_reason'] && ! $isRunning ? '' : 'hidden' }}">
                    {{ $status['busy_reason'] }}
                </p>
            </div>
            <p id="retry-hint" class="mt-3 text-sm text-amber-800 {{ $status['counts']['failed'] > 0 && ! $isRunning ? '' : 'hidden' }}">
                取得に失敗した日付があります。同じボタンで、失敗した日付も取り直せます。
            </p>
        </section>

        {{-- 4. 進捗（処理中のみ） --}}
        <section id="progress-section" aria-labelledby="progress-heading"
                 class="rounded-lg border border-blue-200 bg-blue-50 p-6 {{ $isRunning ? '' : 'hidden' }}">
            <div class="flex flex-wrap items-center justify-between gap-4">
                <h2 id="progress-heading" class="text-lg font-bold text-slate-900">取得中</h2>
                <button type="button" id="cancel-button"
                        @disabled($run['cancel_requested'] ?? false)
                        class="rounded-md border border-red-300 bg-white px-4 py-2 text-sm font-medium text-red-700 hover:bg-red-50 disabled:cursor-not-allowed disabled:opacity-50">
                    中止
                </button>
            </div>
            <p class="mt-3 text-sm text-slate-700">
                <span data-field="run.processed_days" data-format="number">{{ number_format($run['processed_days'] ?? 0) }}</span>
                ／
                <span data-field="run.target_days" data-format="number">{{ number_format($run['target_days'] ?? 0) }}</span> 日
                （失敗 <span data-field="run.failed_days" data-format="number">{{ number_format($run['failed_days'] ?? 0) }}</span> 日）
            </p>
            <div class="mt-2 h-2 overflow-hidden rounded-full bg-blue-100" role="progressbar" aria-label="取得の進捗">
                <div id="progress-bar" class="h-full bg-blue-600 transition-all"
                     style="width: {{ ($run['target_days'] ?? 0) > 0 ? round($run['processed_days'] / $run['target_days'] * 100) : 0 }}%"></div>
            </div>
            <p class="mt-3 text-sm text-slate-700">処理中の日付：<span data-field="run.processing_date">{{ $run['processing_date'] ?? $dash }}</span></p>
            <p id="retry-message" class="mt-2 text-sm text-amber-800 {{ ($run['retry_message'] ?? null) ? '' : 'hidden' }}">
                再試行中：<span data-field="run.retry_message">{{ $run['retry_message'] ?? '' }}</span>
            </p>
            <p id="cancel-requested" class="mt-2 text-sm text-red-700 {{ ($run['cancel_requested'] ?? false) ? '' : 'hidden' }}">
                中止しています… 日付の区切りで停止します。
            </p>
            <p id="poll-error" class="mt-2 hidden text-sm text-red-700">状況を取得できません。再試行しています…</p>
            <p class="mt-3 text-xs text-slate-500">この画面を閉じても取得は続きます。</p>
        </section>

        {{-- 5. 直近の実行結果 --}}
        <section id="result-section" aria-labelledby="result-heading"
                 class="rounded-lg border border-slate-200 bg-white p-6 {{ $run ? '' : 'hidden' }}">
            <h2 id="result-heading" class="text-lg font-bold text-slate-900">直近の実行結果</h2>
            <dl class="mt-4 grid gap-4 text-sm sm:grid-cols-3">
                <div>
                    <dt class="text-slate-500">開始</dt>
                    <dd class="mt-1 text-slate-900" data-field="run.started_at">{{ $run['started_at'] ?? $dash }}</dd>
                </div>
                <div>
                    <dt class="text-slate-500">終了</dt>
                    <dd class="mt-1 text-slate-900" data-field="run.finished_at">{{ $run['finished_at'] ?? $dash }}</dd>
                </div>
                <div>
                    <dt class="text-slate-500">失敗日数</dt>
                    <dd class="mt-1 text-slate-900"><span data-field="run.failed_days" data-format="number">{{ number_format($run['failed_days'] ?? 0) }}</span> 日</dd>
                </div>
                <div>
                    <dt class="text-slate-500">取得件数</dt>
                    <dd class="mt-1 text-slate-900"><span data-field="run.fetched_count" data-format="number">{{ number_format($run['fetched_count'] ?? 0) }}</span> 件</dd>
                </div>
                <div>
                    <dt class="text-slate-500">登録件数</dt>
                    <dd class="mt-1 text-slate-900"><span data-field="run.inserted_count" data-format="number">{{ number_format($run['inserted_count'] ?? 0) }}</span> 件</dd>
                </div>
                <div>
                    <dt class="text-slate-500">更新件数</dt>
                    <dd class="mt-1 text-slate-900"><span data-field="run.updated_count" data-format="number">{{ number_format($run['updated_count'] ?? 0) }}</span> 件</dd>
                </div>
            </dl>
            <p id="run-error" class="mt-4 text-sm text-red-700 {{ ($run['error_message'] ?? null) ? '' : 'hidden' }}">
                エラー：<span data-field="run.error_message">{{ $run['error_message'] ?? '' }}</span>
            </p>

            <div id="failed-dates" class="mt-6 {{ $status['failed_dates'] ? '' : 'hidden' }}">
                <h3 class="text-sm font-bold text-slate-900">失敗した日付（古い順、最大 {{ \App\Services\MarketData\FetchStatusSummary::FAILED_DATES_LIMIT }} 件）</h3>
                <table class="mt-2 w-full text-left text-sm">
                    <thead class="border-b border-slate-200 text-slate-500">
                        <tr>
                            <th class="py-2 pr-4 font-medium">日付</th>
                            <th class="py-2 font-medium">エラー概要</th>
                        </tr>
                    </thead>
                    <tbody id="failed-dates-body" class="divide-y divide-slate-100">
                        @foreach ($status['failed_dates'] as $failed)
                            <tr>
                                <td class="py-2 pr-4 whitespace-nowrap">{{ $failed['date'] }}</td>
                                <td class="py-2">{{ $failed['error_message'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>

        {{-- 事前計算（銘柄×営業日ごとの MA・上昇率・買った場合の結果。docs/03 §14）。進み具合は resources/js/dashboard.js がポーリングする --}}
        <section class="rounded-lg border border-slate-200 bg-white p-6" data-metrics data-status-url="{{ route('metrics.status') }}" data-build-url="{{ route('metrics.build') }}">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-lg font-bold text-slate-900">事前計算</h2>
                    <p class="mt-1 text-sm text-slate-600">銘柄×営業日ごとの MA・上昇率・出来高倍率・値動きと、その日に買った場合の結果を DB に持ちます（検証の集計用）。データ取得が終わると自動で計算し直します（数分かかります）。</p>
                    <p class="mt-2 text-sm text-slate-700" data-metrics-text>
                        @if ($metrics['running'])
                            計算中…（{{ number_format($metrics['processed']) }}／{{ number_format($metrics['total']) }} 銘柄）
                        @elseif ($metrics['last_completed_at'])
                            最後に計算した日時：{{ $metrics['last_completed_at'] }}（{{ number_format($metrics['row_count']) }} 行）
                        @else
                            まだ計算していません。
                        @endif
                    </p>
                    <p class="mt-1 text-sm text-red-600" data-metrics-error>{{ $metrics['failed_message'] }}</p>
                </div>
                <button type="button" class="rounded-md border border-slate-300 px-3 py-1.5 text-sm text-slate-700 hover:bg-slate-50 disabled:opacity-40" data-metrics-build @disabled($metrics['running'])>すべて計算し直す</button>
            </div>
        </section>

        {{-- 参考データ（TOPIX・財務サマリー。2026-11-20、ためておくだけでバックテストにはまだ使わない。docs/01） --}}
        <section class="rounded-lg border border-slate-200 bg-white p-6">
            <h2 class="text-lg font-bold text-slate-900">参考データ</h2>
            <p class="mt-1 text-sm text-slate-600">データ取得のたびに、増えた分を取り込みます（バックテストにはまだ使いません）。最後の日が古いままなら、取り込めていません（詳しくは storage/logs）。</p>
            <table class="mt-3 text-sm">
                <thead class="text-left text-slate-500">
                    <tr><th class="pr-6 font-normal">データ</th><th class="pr-6 font-normal">件数</th><th class="pr-6 font-normal">最初の日</th><th class="font-normal">最後の日</th></tr>
                </thead>
                <tbody class="text-slate-800">
                    @foreach ($reference as $row)
                        <tr>
                            <td class="pr-6">{{ $row['label'] }}</td>
                            <td class="pr-6 tabular-nums">{{ number_format($row['count']) }} 件</td>
                            <td class="pr-6 tabular-nums">{{ $row['first'] ?? '—' }}</td>
                            <td class="tabular-nums">{{ $row['last'] ?? '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>

        {{-- 銘柄セット（バックテストの対象にする銘柄の一覧）への入口 --}}
        <section class="rounded-lg border border-slate-200 bg-white p-6">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-lg font-bold text-slate-900">銘柄セット</h2>
                    <p class="mt-1 text-sm text-slate-600">バックテストの対象にする銘柄を自由に選んで登録します（登録済み {{ number_format($stockSetCount) }} 件）。バックテストの実行画面で、市場の代わりに選べます。</p>
                </div>
                <div class="flex gap-2 text-sm">
                    <a href="{{ route('stock-sets.index') }}" class="rounded-md border border-slate-300 px-3 py-1.5 text-slate-700 hover:bg-slate-50">銘柄セット一覧へ</a>
                    <a href="{{ route('stock-sets.create') }}" class="rounded-md bg-slate-900 px-3 py-1.5 font-medium text-white hover:bg-slate-700">＋ 新しく作る</a>
                </div>
            </div>
        </section>
    </div>

    <x-confirm-modal id="cancel-modal" title="データ取得を中止しますか？" confirm-label="中止する" cancel-label="続ける">
        取得済みの日付は残ります。再度「未取得データを取得」を押すと、続きから取得します。
    </x-confirm-modal>
@endsection

{{--
    自動運用のダッシュボード（docs/06 §7）。アプリの最初の画面。
    運用を 1 行ずつ並べる。名前を押すと運用の詳細（trading.show）を開く
--}}
@extends('layouts.app')

@section('title', '自動運用')
@section('heading', '自動運用')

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
        $kindLabel = \App\Models\Portfolio::KIND_LABELS;
    @endphp
    @php use App\Support\Format; use App\Models\PlannedOrder; use App\Models\PortfolioPosition; @endphp
    <div class="space-y-6">
        {{-- 本物の証券会社のログイン・口座の目安・API の利用条件と、未読のお知らせ（本番もテストも。テストは【テスト】付き）。
             タブは運用の一覧だけを切り替える（2026-11-24 利用者の依頼。作り物の証券会社のログイン・口座・突き合わせは出さない） --}}
        <section class="{{ $card }}">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div class="space-y-1 text-sm">
                    <p>
                        <span class="font-medium text-slate-700">kabuステーション：</span>
                        @if ($broker['unset'])
                            <span class="font-bold text-slate-700">未設定です</span>
                        @elseif ($broker['available'])
                            <span class="font-bold text-green-700">ログイン中</span>
                        @else
                            <span class="font-bold text-red-700">ログインしていません</span>（注文予定は {{ config('services.kabu.send_deadline') }} までにログインすれば送ります）
                        @endif
                    </p>
                    @php
                        $stale = $schedulerTick === null || \Carbon\Carbon::parse($schedulerTick)->lt(now()->subMinutes(config('trading.scheduler_stale_minutes')));
                        $runLabel = ['running' => '途中', 'completed' => '済み', 'failed' => '止まった'];
                        $runClass = ['running' => 'text-slate-700', 'completed' => 'text-green-700', 'failed' => 'font-bold text-red-700'];
                    @endphp
                    <p class="{{ $stale ? 'font-bold text-red-700' : 'text-slate-600' }}">
                        毎日の自動実行：{{ $stale ? 'スケジューラが動いていません（'.($schedulerTick ? '最後 '.\Carbon\Carbon::parse($schedulerTick)->format('m/d H:i') : 'まだ一度も動いていません').'）。sail up -d で立ち上げてください' : '動いています' }}
                    </p>
                    <ul class="ml-4 list-disc text-slate-600">
                        @foreach (['evening' => '夕方（'.config('trading.evening_start').'〜）', 'morning' => '朝の送信（'.config('trading.morning_start').'〜）', 'import' => '取り込み（'.config('trading.import_start').'〜）'] as $kind => $label)
                            @php $r = $runs[$kind] ?? null; @endphp
                            <li>{{ $label }}：
                                @if ($r)
                                    {{ \App\Support\Format::date($r->run_date) }} <span class="{{ $runClass[$r->status] ?? '' }}">{{ $runLabel[$r->status] ?? $r->status }}</span>
                                    @if ($r->status === 'running' && $kind === 'evening')（{{ \App\Services\Trading\EveningRun::stepLabel($r->summary['step'] ?? 'fetch') }}）@endif
                                    @if ($r->message)<span class="text-xs">　{{ $r->message }}</span>@endif
                                @else
                                    まだありません
                                @endif
                            </li>
                        @endforeach
                    </ul>
                    <p class="text-slate-600">
                        最後の突き合わせ：
                        @if ($snapshot)
                            {{ Format::date($snapshot->date) }}
                            {!! $snapshot->matched ? '<span class="text-green-700">合っている</span>' : '<span class="font-bold text-amber-700">合わない（お知らせを見てください）</span>' !!}
                        @else
                            まだありません
                        @endif
                    </p>
                    @if ($snapshot && $snapshot->holdings_value !== null)
                        @php $account = $snapshot->cash + $snapshot->holdings_value; @endphp
                        <p class="pt-2">
                            <span class="font-medium text-slate-700">口座の目安：</span><span class="text-lg font-bold">{{ Format::yen($account) }}</span>
                            <span class="text-slate-600">＝ 買付余力 {{ Format::yen($snapshot->cash) }} ＋ 持ち株の時価 {{ Format::yen($snapshot->holdings_value) }}（{{ Format::date($snapshot->date) }} の取り込み）</span>
                        </p>
                        @if ($totals['count'] > 0)
                            <p class="text-slate-600">
                                本番の運用額の合計 {{ Format::yen($totals['capital']) }}（{{ $totals['count'] }} 本・帳簿の評価額の合計 {{ Format::yen($totals['value']) }}）。
                                口座の目安は運用額の合計の <span class="font-bold {{ $account < $totals['capital'] * 1.5 ? 'text-amber-700' : '' }}">{{ number_format($account / $totals['capital'], 2) }} 倍</span>です（要件書：口座には運用額の約 2 倍を置く）。
                            </p>
                        @endif
                        <p class="text-xs text-slate-500">口座の目安には、アプリの帳簿の外（手で買った株など）も入ります。売った代金の受け渡し前などは、kabuステーションの総資産とずれることがあります。</p>
                    @elseif ($snapshot)
                        <p class="text-slate-600">買付余力 {{ Format::yen($snapshot->cash) }}（{{ Format::date($snapshot->date) }} の取り込み）</p>
                    @endif
                    @if ($hasLive)
                        <p class="{{ ($api['level'] ?? null) === 'danger' ? 'font-bold text-red-700' : (($api['level'] ?? null) === 'warn' ? 'font-bold text-amber-700' : 'text-slate-600') }}">
                            API の利用条件：{{ Format::date($api['since']) }} の約定から {{ $api['days'] }} 日
                            （{{ \App\Domain\Trading\ApiUsageWatch::WARN_DAYS }} 日で注意、{{ \App\Domain\Trading\ApiUsageWatch::DANGER_DAYS }} 日で重いお知らせ。条件は直近約 3 か月に約定 1 回以上）
                        </p>
                    @endif
                </div>
                @if ($hasLive)
                    <form method="POST" action="{{ route('trading.manual-fill') }}" class="flex items-end gap-2 text-sm">
                        @csrf
                        <div>
                            <label for="manual-fill-date" class="block text-xs text-slate-600">アプリの外で手で約定した日</label>
                            <input id="manual-fill-date" name="date" type="date" max="{{ now()->toDateString() }}" value="{{ old('date', now()->toDateString()) }}" class="mt-1 rounded-md border border-slate-300 px-2 py-1.5 text-sm">
                            <x-field-error name="date" />
                        </div>
                        <button type="submit" class="rounded-md border border-slate-300 bg-white px-3 py-1.5 text-slate-700 hover:bg-slate-50">手で約定した日を記録</button>
                    </form>
                @endif
            </div>
        </section>

        {{-- 未読のお知らせ（本番もテストも） --}}
        @if ($notifications->isNotEmpty())
            <section class="space-y-2">
                @foreach ($notifications as $n)
                    <div class="rounded-lg border p-3 text-sm {{ $levelClass[$n->level] }}">
                        <p class="font-bold">{{ $n->portfolio?->isTest() && ! str_starts_with($n->title, \App\Services\Trading\Notifier::TEST_MARK) ? \App\Services\Trading\Notifier::TEST_MARK : '' }}{{ $n->title }}</p>
                        @if ($n->body)<p class="mt-1 whitespace-pre-line">{{ $n->body }}</p>@endif
                    </div>
                @endforeach
                <p class="text-right text-sm"><a href="{{ route('trading.notifications') }}" class="text-blue-700 hover:underline">お知らせをすべて見る →</a></p>
            </section>
        @endif

        <div class="flex flex-wrap items-center justify-between gap-2">
@php $tabClass = fn ($on) => 'rounded-md px-3 py-1.5 text-sm font-medium '.($on ? 'bg-slate-900 text-white' : 'border border-slate-300 bg-white text-slate-700 hover:bg-slate-50'); @endphp
            <nav class="flex gap-2" aria-label="本番と確かめ用の切り替え">
                <a href="{{ route('trading.index') }}" class="{{ $tabClass(! $test) }}">本番</a>
                <a href="{{ route('trading.index', ['test' => 1]) }}" class="{{ $tabClass($test) }}">テストデータ</a>
            </nav>
            <a href="{{ route('trading.portfolios.create') }}" class="rounded-md bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">運用を作る</a>
        </div>

        @if ($cards === [])
            <section class="{{ $card }} text-sm text-slate-600">
                @if ($test)
                    テストデータの運用はありません。「運用を作る」で試運転を作るか、trading:try-broker（作り物の証券会社）や trading:replay（過去の日付）で作ると、ここに出ます。
                @else
                    本番の運用がまだありません。「運用を作る」から作ってください。
                @endif
            </section>
        @endif

        @if ($cards !== [])
            <section class="{{ $card }}">
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="border-b border-slate-200 whitespace-nowrap text-slate-500">
                            <tr><th class="{{ $th }}">運用</th><th class="{{ $th }}">売買ルール</th><th class="{{ $th }} text-right">評価額</th><th class="{{ $th }} text-right">利回り</th><th class="{{ $th }} text-right">市場平均との差</th><th class="{{ $th }} text-right">最大 DD</th><th class="{{ $th }} text-right">持ち株</th><th class="{{ $th }} text-right">注文予定</th><th class="{{ $th }}">状態</th></tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @foreach ($cards as $c)
                                @php $p = $c['portfolio']; $last = $c['last']; @endphp
                                <tr class="hover:bg-slate-50">
                                    <td class="{{ $td }}">
                                        <a href="{{ route('trading.show', $p) }}" class="font-medium text-blue-700 hover:underline">{{ $p->name }}</a>
                                        <div class="text-xs text-slate-500">{{ $kindLabel[$p->kind] ?? $p->kind }}・{{ number_format($p->capital / 10000) }} 万円・保有 {{ $p->holdings }}</div>
                                    </td>
                                    <td class="{{ $td }} text-xs">{{ $p->condition_snapshot['name'] ?? '—' }}</td>
                                    <td class="{{ $td }} whitespace-nowrap text-right">{{ $last ? Format::yen($last->value) : '—' }}@if ($last)<div class="text-xs text-slate-500">{{ Format::date($last->date) }}</div>@endif</td>
                                    <td class="{{ $td }} whitespace-nowrap text-right {{ $cls($c['return']) }}">{{ $pct($c['return']) }}</td>
                                    <td class="{{ $td }} whitespace-nowrap text-right {{ $cls($c['excess']) }}">{{ $pt($c['excess']) }}</td>
                                    <td class="{{ $td }} whitespace-nowrap text-right">{{ $last ? $pct($last->drawdown) : '—' }}</td>
                                    <td class="{{ $td }} whitespace-nowrap text-right">{{ count($c['positions']) }} / {{ $p->holdings }}</td>
                                    <td class="{{ $td }} whitespace-nowrap text-right">{{ $c['orders']->where('side', 'sell')->count() }} 売・{{ $c['orders']->where('side', 'buy')->count() }} 買</td>
                                    <td class="{{ $td }} whitespace-nowrap {{ $p->isStopped() ? 'font-bold text-red-700' : 'text-emerald-700' }}">{{ $p->statusLabel() }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="mt-2 text-xs text-slate-500">運用の名前を押すと、グラフ・持ち株・注文予定・帳簿への入口がある詳細を開きます。利回りは 評価額 ÷ 運用額、市場平均との差は運用を始めた日からです。</p>
            </section>
        @endif
    </div>
@endsection

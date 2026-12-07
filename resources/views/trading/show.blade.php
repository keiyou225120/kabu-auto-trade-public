{{--
    運用の詳細（docs/06 §7）：今のルール・評価額と最大 DD・市場平均との差・グラフ・持ち株・注文予定。自動運用の一覧から開く
--}}
@extends('layouts.app')

@section('title', $c['portfolio']->name)
@section('heading', $c['portfolio']->name)

@push('scripts')
    @vite('resources/js/trading.js')
@endpush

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
        <p><a href="{{ route('trading.index', ['test' => $c['portfolio']->kind === 'live' ? null : 1]) }}" class="text-sm text-blue-700 hover:underline">← 自動運用の一覧へ戻る</a></p>
        @php $p = $c['portfolio']; $last = $c['last']; @endphp
        <section class="{{ $card }} space-y-5">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 class="text-lg font-bold text-slate-900">
                        {{ $p->name }}
                        <span class="ml-1 rounded bg-slate-100 px-2 py-0.5 text-xs font-normal text-slate-600">{{ $kindLabel[$p->kind] ?? $p->kind }}</span>
                        <span class="ml-1 rounded px-2 py-0.5 text-xs font-normal {{ $p->isStopped() ? 'bg-red-100 text-red-800' : 'bg-emerald-100 text-emerald-800' }}">{{ $p->statusLabel() }}</span>
                    </h2>
                    @php $rule = $p->condition_snapshot; @endphp
                    <p class="mt-1 text-sm text-slate-600">
                        売買ルール：<span class="font-medium text-slate-900">{{ $rule['name'] }}</span>／運用額 {{ Format::yen($p->capital) }}・保有 {{ $p->holdings }} 銘柄・判断の日 {{ \App\Models\SimulationCondition::DECISION_FREQUENCIES[$rule['decision_frequency'] ?? 'daily'] ?? '' }}
                        ・対象 {{ \App\Services\Backtest\BacktestTarget::label($p->targetSpec()) }}・CSV の自動書き出し {{ $p->csv_auto ? 'ON' : 'OFF' }}
                    </p>
                </div>
                <div class="flex gap-2 text-sm">
                    <a href="{{ route('trading.ledger', $p) }}" class="rounded-md border border-slate-300 bg-white px-3 py-1.5 text-slate-700 hover:bg-slate-50">帳簿</a>
                    @if (in_array($p->kind, \App\Models\Portfolio::SCHEDULED_KINDS, true))
                        <a href="{{ route('trading.portfolios.edit', $p) }}" class="rounded-md border border-slate-300 bg-white px-3 py-1.5 text-slate-700 hover:bg-slate-50">運用の設定</a>
                        <form method="POST" action="{{ route('trading.portfolios.toggle', $p) }}" onsubmit="return confirm('{{ $p->isStopped() ? '開始します。次の判断の日から買います。' : '停止中にします。売りは続け、新規の買いだけ止めます。' }}よろしいですか？')">
                            @csrf
                            <button type="submit" class="rounded-md px-3 py-1.5 font-medium text-white {{ $p->isStopped() ? 'bg-emerald-700 hover:bg-emerald-600' : 'bg-red-700 hover:bg-red-600' }}">{{ $p->isStopped() ? '開始' : '停止' }}</button>
                        </form>
                    @endif
                </div>
            </div>

            @if ($p->isStopped() && $p->stop_reason !== \App\Models\Portfolio::STOP_FINISHED)
                <div class="rounded-md border border-red-300 bg-red-50 p-3 text-sm text-red-800">
                    @if ($p->stop_reason === \App\Models\Portfolio::STOP_DRAWDOWN)
                        最大 DD が {{ \App\Models\Portfolio::MAX_DRAWDOWN_PCT }}% に達したので、{{ Format::date($p->stopped_on) }} の判定から停止中です。
                    @else
                        {{ Format::date($p->stopped_on) }} から停止中です（手動）。
                    @endif
                    売りは続け、新規の買いだけ止めています。「開始」で再開します。急いで手放したいときは、kabuステーションで手で売ってください（9:30 の取り込みで帳簿に入ります）。
                </div>
            @endif

            @if ($last)
                <dl class="grid gap-4 text-sm sm:grid-cols-5">
                    <div><dt class="text-slate-500">評価額（{{ Format::date($last->date) }}）</dt><dd class="text-lg font-bold">{{ Format::yen($last->value) }}</dd></div>
                    <div><dt class="text-slate-500">利回り</dt><dd class="text-lg font-bold {{ $cls($c['return']) }}">{{ $pct($c['return']) }}</dd></div>
                    <div><dt class="text-slate-500">市場平均との差</dt><dd class="text-lg font-bold {{ $cls($c['excess']) }}">{{ $pt($c['excess']) }}</dd><dd class="text-xs text-slate-500">市場平均 {{ $pct($c['market']) }}</dd></div>
                    <div><dt class="text-slate-500">最大 DD（今の下げ）</dt><dd class="text-lg font-bold {{ $last->drawdown <= -15 ? 'text-red-700' : '' }}">{{ $pct($last->drawdown) }}</dd><dd class="text-xs text-slate-500">最高値 {{ Format::yen($last->peak) }}・{{ \App\Models\Portfolio::MAX_DRAWDOWN_PCT }}% で新規買いを止める</dd></div>
                    <div><dt class="text-slate-500">確定損益／含み損益</dt><dd class="font-medium"><span class="{{ Format::pnlClass($last->realized) }}">{{ Format::yen($last->realized, true) }}</span>／<span class="{{ Format::pnlClass($last->unrealized) }}">{{ Format::yen($last->unrealized, true) }}</span></dd></div>
                </dl>
                <div class="h-56"><canvas data-trading-chart='@json($c['series'])'></canvas></div>
            @else
                <p class="text-sm text-slate-600">まだ判定していません。</p>
            @endif

            <div>
                <h3 class="font-bold text-slate-900">持ち株（{{ count($c['positions']) }} / {{ $p->holdings }}）@if (count($c['positions']) > $p->holdings)<span class="ml-2 text-sm font-normal text-amber-700">保有数を超えています（売れなかった売りを出し直し中）</span>@endif</h3>
                @if ($c['positions'] === [])
                    <p class="mt-2 text-sm text-slate-600">持ち株はありません。</p>
                @else
                    <div class="mt-2 overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="border-b border-slate-200 whitespace-nowrap text-slate-500">
                                <tr><th class="{{ $th }}">銘柄</th><th class="{{ $th }}">買った日</th><th class="{{ $th }} text-right">株数</th><th class="{{ $th }} text-right">買値</th><th class="{{ $th }} text-right">終値</th><th class="{{ $th }} text-right">最高値</th>@if ($c['trailing_pct'] !== null)<th class="{{ $th }} text-right">売る線（−{{ $c['trailing_pct'] + 0 }}%）</th>@endif<th class="{{ $th }} text-right">含み損益</th><th class="{{ $th }}">買ったときのルール</th></tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100 whitespace-nowrap">
                                @foreach ($c['positions'] as $x)
                                    <tr>
                                        <td class="{{ $td }}">{{ substr($x['p']->code, 0, 4) }} {{ $x['name'] }}</td>
                                        <td class="{{ $td }}">{{ Format::date($x['p']->buy_date) }}</td>
                                        <td class="{{ $td }} text-right">{{ number_format($x['p']->shares) }}</td>
                                        <td class="{{ $td }} text-right">{{ Format::price($x['p']->buy_price) }}</td>
                                        <td class="{{ $td }} text-right">{{ Format::price($x['p']->last_price) }}</td>
                                        <td class="{{ $td }} text-right">{{ Format::price($x['p']->peak) }}</td>
                                        @if ($c['trailing_pct'] !== null)<td class="{{ $td }} text-right {{ $x['p']->last_price <= $x['line'] * 1.03 ? 'font-bold text-amber-700' : '' }}">{{ Format::price($x['line']) }}</td>@endif
                                        <td class="{{ $td }} text-right {{ Format::pnlClass($x['unrealized']) }}">{{ Format::yen($x['unrealized'], true) }}</td>
                                        <td class="{{ $td }} text-slate-500">{{ $x['p']->rule_name ?? '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>

            <div>
                <h3 class="font-bold text-slate-900">注文予定（{{ Format::date($p->last_decision_on) }} の判定・翌営業日の寄成）</h3>
                @if ($c['orders']->isEmpty())
                    <p class="mt-2 text-sm text-slate-600">注文予定はありません。</p>
                @else
                    <div class="mt-2 overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="border-b border-slate-200 whitespace-nowrap text-slate-500">
                                <tr><th class="{{ $th }}">売り買い</th><th class="{{ $th }}">銘柄</th><th class="{{ $th }} text-right">株数</th><th class="{{ $th }}">理由</th><th class="{{ $th }}">状態</th><th class="{{ $th }} text-right">約定</th><th class="{{ $th }}">メモ</th></tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                @foreach ($c['orders'] as $o)
                                    <tr>
                                        <td class="{{ $td }} whitespace-nowrap font-medium {{ $o->side === 'buy' ? 'text-red-700' : 'text-blue-700' }}">{{ $o->side === 'buy' ? '買い' : '売り' }}</td>
                                        <td class="{{ $td }} whitespace-nowrap">{{ substr($o->code, 0, 4) }} {{ $c['names'][$o->code] ?? '' }}</td>
                                        <td class="{{ $td }} text-right">{{ number_format($o->shares) }}</td>
                                        <td class="{{ $td }} whitespace-nowrap">{{ $o->side === 'buy' ? $o->rank.' 位' : (PortfolioPosition::REASON_LABELS[$o->reason] ?? $o->reason) }}</td>
                                        <td class="{{ $td }} whitespace-nowrap {{ in_array($o->status, ['error', 'skipped'], true) ? 'font-bold text-amber-700' : '' }}">{{ PlannedOrder::STATUS_LABELS[$o->status] ?? $o->status }}</td>
                                        <td class="{{ $td }} whitespace-nowrap text-right">{{ $o->filled_shares ? number_format($o->filled_shares).' 株 @ '.Format::price($o->filled_price) : '' }}</td>
                                        <td class="{{ $td }} text-xs text-slate-500">{{ $o->error_message }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </section>

        <section class="{{ $card }}">
                <h2 class="text-lg font-bold text-slate-900">CSV を書き出す</h2>
                <p class="mt-1 text-sm text-slate-600">選んだ日までの月ごとの成績・その日か直前の判断の日の判断（並びの上位 30・物差しの値・外した銘柄）・そこからの予定・約定の 4 つを zip でダウンロードします。判断の日でない日も選べます（空なら最後に評価した日）。</p>
                <form method="GET" action="{{ route('trading.portfolios.report', $p) }}" class="mt-3 flex flex-wrap items-end gap-3 text-sm">
                    <label>日 <input type="date" name="date" class="ml-1 rounded-md border border-slate-300 px-2 py-1"></label>
                    <button type="submit" class="rounded-md bg-slate-900 px-3 py-1.5 font-medium text-white hover:bg-slate-700">CSV を書き出す</button>
                </form>
            </section>
            <details class="{{ $card }}">
                <summary class="cursor-pointer text-lg font-bold text-slate-900">使っている売買ルールの中身（使い始めたときの写し）</summary>
                <div class="mt-4">@include('conditions._details', ['condition' => $p->snapshotCondition()])</div>
            </details>

        {{-- 運用を削除する（停止中だけ。2026-11-24） --}}
        <section class="{{ $card }}">
            <h2 class="text-lg font-bold text-slate-900">この運用を削除する</h2>
            @if ($p->isStopped())
                <p class="mt-1 text-sm text-slate-600">帳簿（持ち株・注文予定・日ごとの評価・お知らせ）も一緒に消えます。元には戻せません。@if ($p->kind === 'live')本番の運用は、持ち株が残っていると削除できません。@endif</p>
                <form method="POST" action="{{ route('trading.portfolios.destroy', $p) }}" class="mt-3" onsubmit="return confirm('運用「{{ $p->name }}」を削除します。帳簿も消え、元には戻せません。よろしいですか？')">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="rounded-md border border-red-300 bg-white px-3 py-1.5 text-sm font-medium text-red-700 hover:bg-red-50">この運用を削除する</button>
                </form>
            @else
                <p class="mt-1 text-sm text-slate-600">削除できるのは停止中の運用だけです。先に上の「停止」を押してください。</p>
            @endif
        </section>
    </div>
@endsection

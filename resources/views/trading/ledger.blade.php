{{--
    帳簿（docs/06 §7）：運用ごとの売買の履歴（約定値・株数・理由）・月ごとの成績・切り替え期間の成績（見直しの合図）・注文の履歴・突き合わせの履歴
--}}
@extends('layouts.app')

@section('title', '帳簿 '.$portfolio->name)
@section('heading', '帳簿：'.$portfolio->name)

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
    @php use App\Support\Format; use App\Models\PortfolioPosition; @endphp
    <div class="space-y-6">
        <p><a href="{{ route('trading.show', $portfolio) }}" class="text-sm text-blue-700 hover:underline">← 運用の詳細へ戻る</a></p>

        <section class="{{ $card }}">
            <h2 class="text-lg font-bold text-slate-900">売買の履歴（{{ $summary['trades'] }} 件）</h2>
            <p class="mt-1 text-sm text-slate-600">
                勝ち {{ $summary['wins'] }} 件（勝率 {{ $summary['trades'] ? number_format($summary['wins'] / $summary['trades'] * 100, 1) : '—' }}%）／確定損益
                <span class="{{ Format::pnlClass($summary['pnl']) }}">{{ Format::yen($summary['pnl'], true) }}</span>（手数料・税金は入れていません）
            </p>
            @if ($closed->isEmpty())
                <p class="mt-3 text-sm text-slate-600">まだ売買はありません。</p>
            @else
                <div class="mt-3 max-h-[32rem] overflow-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="sticky top-0 border-b border-slate-200 bg-white whitespace-nowrap text-slate-500">
                            <tr><th class="{{ $th }}">銘柄</th><th class="{{ $th }}">買った日</th><th class="{{ $th }} text-right">買値</th><th class="{{ $th }}">売った日</th><th class="{{ $th }} text-right">売値</th><th class="{{ $th }} text-right">株数</th><th class="{{ $th }}">理由</th><th class="{{ $th }} text-right">損益</th><th class="{{ $th }}">買ったときのルール</th></tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 whitespace-nowrap">
                            @foreach ($closed as $p)
                                <tr>
                                    <td class="{{ $td }}">{{ substr($p->code, 0, 4) }} {{ $names[$p->code] ?? '' }}</td>
                                    <td class="{{ $td }}">{{ Format::date($p->buy_date) }}</td>
                                    <td class="{{ $td }} text-right">{{ Format::price($p->buy_price) }}</td>
                                    <td class="{{ $td }}">{{ Format::date($p->sell_date) }}</td>
                                    <td class="{{ $td }} text-right">{{ Format::price($p->sell_price) }}</td>
                                    <td class="{{ $td }} text-right">{{ number_format($p->shares) }}</td>
                                    <td class="{{ $td }}">{{ PortfolioPosition::REASON_LABELS[$p->sell_reason] ?? $p->sell_reason }}</td>
                                    <td class="{{ $td }} text-right {{ Format::pnlClass($p->pnl) }}">{{ Format::yen($p->pnl, true) }}</td>
                                    <td class="{{ $td }} text-slate-500">{{ $p->rule_name ?? '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>

        <div class="grid gap-6 lg:grid-cols-2">
            <section class="{{ $card }}">
                <h2 class="text-lg font-bold text-slate-900">月ごとの成績</h2>
                <p class="mt-1 text-xs text-slate-500">前の月の最後の評価額から、その月の最後の評価額まで（最初の月は運用額から）。市場平均は同じ日の間の、株価範囲内のプライム普通株の平均です。</p>
                <table class="mt-3 w-full text-left text-sm">
                    <thead class="border-b border-slate-200 whitespace-nowrap text-slate-500">
                        <tr><th class="{{ $th }}">月</th><th class="{{ $th }} text-right">月末の評価額</th><th class="{{ $th }} text-right">利回り</th><th class="{{ $th }} text-right">市場平均</th><th class="{{ $th }} text-right">差</th></tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 whitespace-nowrap">
                        @forelse ($monthly as $m)
                            <tr><td class="{{ $td }}">{{ $m['month'] }}</td><td class="{{ $td }} text-right">{{ Format::yen($m['value']) }}</td><td class="{{ $td }} text-right {{ $cls($m['return']) }}">{{ $pct($m['return']) }}</td><td class="{{ $td }} text-right">{{ $pct($m['market']) }}</td><td class="{{ $td }} text-right {{ $cls($m['excess']) }}">{{ $pt($m['excess']) }}</td></tr>
                        @empty
                            <tr><td colspan="5" class="{{ $td }} text-slate-600">まだありません。</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </section>

            {{-- 売買ルールを使う運用：月ごとの成績と見直しの合図（月の最後の営業日に作る。docs/06 §9） --}}
            <section class="{{ $card }}">
                <h2 class="text-lg font-bold text-slate-900">月ごとの成績（見直しの合図）</h2>
                <p class="mt-1 text-xs text-slate-500">
                    {{ \App\Services\Trading\MonthlyReport::STREAK_MONTHS }} か月続けて市場平均を下回る・直近 {{ \App\Services\Trading\MonthlyReport::SUM_MONTHS }} か月の合計で市場平均を下回る・その月の損益率（その月の損益 ÷ 前の月末の評価額）が {{ \App\Services\Trading\MonthlyReport::LOSS_PCT }}% 以下、のどれかで合図を出します。
                    市場平均は、前の月末の調整前終値が株価の範囲内の対象銘柄の等金額平均です。
                </p>
                <table class="mt-3 w-full text-left text-sm">
                    <thead class="border-b border-slate-200 whitespace-nowrap text-slate-500">
                        <tr><th class="{{ $th }}">期間</th><th class="{{ $th }} text-right">損益率</th><th class="{{ $th }} text-right">市場平均</th><th class="{{ $th }} text-right">差</th><th class="{{ $th }} text-right">外した銘柄</th><th class="{{ $th }} text-right">外さなかった銘柄</th><th class="{{ $th }}">合図</th></tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 whitespace-nowrap">
                        @forelse ($months as $m)
                            <tr>
                                <td class="{{ $td }}">{{ Format::date($m->from_date) }}〜{{ Format::date($m->to_date) }}</td>
                                <td class="{{ $td }} text-right {{ $cls($m->return_pct) }}">{{ $pct($m->return_pct) }}</td>
                                <td class="{{ $td }} text-right">{{ $pct($m->market_pct) }}</td>
                                <td class="{{ $td }} text-right {{ $cls($m->market_pct === null ? null : $m->return_pct - $m->market_pct) }}">{{ $pt($m->market_pct === null ? null : $m->return_pct - $m->market_pct) }}</td>
                                <td class="{{ $td }} text-right">{{ $pct($m->cut_pct) }}@if ($m->cut_count !== null)<span class="text-xs text-slate-500">（{{ $m->cut_count }}）</span>@endif</td>
                                <td class="{{ $td }} text-right">{{ $pct($m->kept_pct) }}@if ($m->kept_count !== null)<span class="text-xs text-slate-500">（{{ $m->kept_count }}）</span>@endif</td>
                                <td class="{{ $td }} {{ $m->signals === [] ? 'text-slate-400' : 'font-bold text-amber-700' }}">{{ $m->signals === [] ? '—' : implode('・', array_map(fn ($s) => \App\Services\Trading\MonthlyReport::SIGNAL_LABELS[$s] ?? $s, $m->signals)) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="{{ $td }} text-slate-600">まだありません（月の最後の営業日に作ります）。</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </section>
        </div>

        <section class="{{ $card }}">
            <h2 class="text-lg font-bold text-slate-900">注文の履歴（新しい 300 件）</h2>
            <p class="mt-1 text-xs text-slate-500">余力は、買いを送る前と後の現物買付可能額です（成行の注文 1 つでいくら押さえられたかを見るため）。</p>
            <div class="mt-3 max-h-[32rem] overflow-auto">
                <table class="w-full text-left text-sm">
                    <thead class="sticky top-0 border-b border-slate-200 bg-white whitespace-nowrap text-slate-500">
                        <tr><th class="{{ $th }}">判断の日</th><th class="{{ $th }}">売り買い</th><th class="{{ $th }}">銘柄</th><th class="{{ $th }} text-right">株数</th><th class="{{ $th }}">理由</th><th class="{{ $th }}">状態</th><th class="{{ $th }} text-right">約定</th><th class="{{ $th }} text-right">余力（前→後）</th><th class="{{ $th }}">メモ</th></tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($orders as $o)
                            <tr>
                                <td class="{{ $td }} whitespace-nowrap">{{ Format::date($o->decision_date) }}</td>
                                <td class="{{ $td }} whitespace-nowrap {{ $o->side === 'buy' ? 'text-red-700' : 'text-blue-700' }}">{{ $o->side === 'buy' ? '買い' : '売り' }}</td>
                                <td class="{{ $td }} whitespace-nowrap">{{ substr($o->code, 0, 4) }} {{ $names[$o->code] ?? '' }}</td>
                                <td class="{{ $td }} text-right">{{ number_format($o->shares) }}</td>
                                <td class="{{ $td }} whitespace-nowrap">{{ $o->side === 'buy' ? $o->rank.' 位' : (PortfolioPosition::REASON_LABELS[$o->reason] ?? $o->reason) }}</td>
                                <td class="{{ $td }} whitespace-nowrap {{ in_array($o->status, ['error', 'skipped'], true) ? 'font-bold text-amber-700' : '' }}">{{ $status_labels[$o->status] ?? $o->status }}</td>
                                <td class="{{ $td }} whitespace-nowrap text-right">{{ $o->filled_shares ? number_format($o->filled_shares).' 株 @ '.Format::price($o->filled_price).'（'.Format::date($o->filled_on).'）' : '' }}</td>
                                <td class="{{ $td }} whitespace-nowrap text-right text-xs">{{ $o->cash_before !== null ? Format::yen($o->cash_before).' → '.Format::yen($o->cash_after) : '' }}</td>
                                <td class="{{ $td }} text-xs text-slate-500">{{ $o->error_message }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="9" class="{{ $td }} text-slate-600">まだありません。</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        @if ($snapshots->isNotEmpty())
            <section class="{{ $card }}">
                <h2 class="text-lg font-bold text-slate-900">突き合わせの履歴（口座全体・新しい 30 件）</h2>
                <table class="mt-3 w-full text-left text-sm">
                    <thead class="border-b border-slate-200 whitespace-nowrap text-slate-500">
                        <tr><th class="{{ $th }}">日</th><th class="{{ $th }}">結果</th><th class="{{ $th }} text-right">証券会社の銘柄数</th><th class="{{ $th }} text-right">買付余力</th><th class="{{ $th }}">直したこと・差</th></tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($snapshots as $s)
                            <tr>
                                <td class="{{ $td }} whitespace-nowrap">{{ Format::date($s->date) }}</td>
                                <td class="{{ $td }} whitespace-nowrap {{ $s->matched ? 'text-green-700' : 'font-bold text-amber-700' }}">{{ $s->matched ? '合っている' : '合わない' }}</td>
                                <td class="{{ $td }} text-right">{{ count($s->positions ?? []) }}</td>
                                <td class="{{ $td }} whitespace-nowrap text-right">{{ Format::yen($s->cash) }}</td>
                                <td class="{{ $td }} text-xs text-slate-600">{{ implode('／', $s->reconciliation['fixes'] ?? []) }}{{ collect($s->reconciliation['diffs'] ?? [])->map(fn ($d) => $d['symbol'].' '.$d['kind'])->implode('・') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </section>
        @endif
    </div>
@endsection

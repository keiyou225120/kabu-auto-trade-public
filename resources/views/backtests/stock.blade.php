{{--
    個別銘柄チャート（S8、docs/04 §10）。
    ローソク足・出来高・買い MA・売買マーカーは resources/js/backtest-stock.js が Lightweight Charts で描く。
--}}
@extends('layouts.app')

@section('title', $code.' のチャート')
@section('heading', substr($code, 0, 4).' '.($stock?->name ?? ''))

@push('scripts')
    @vite('resources/js/backtest-stock.js')
@endpush

@section('content')
    <script type="application/json" id="stock-chart-data">@json($chartData)</script>
    @php
        // 結果詳細の「○/○/○ の約定」から来たときは、その日をチャートに青い縦線で示し、戻るときも同じ日を開く
        $markDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) request('date')) ? request('date') : null;
    @endphp

    <div class="space-y-6">
        <div class="flex flex-wrap items-center gap-3 text-sm">
            <a href="{{ route('backtests.show', $markDate ? [$run, 'day' => $markDate] : $run) }}{{ $markDate ? '#day' : '' }}" class="rounded-md border border-slate-300 bg-white px-3 py-1.5 text-slate-700 hover:bg-slate-50">← 結果詳細へ戻る</a>
            <span class="text-slate-600">{{ $run->condition_name }}（{{ Format::date($run->start_date) }}〜{{ Format::date($run->end_date) }}）</span>
        </div>

        <section class="rounded-lg border border-slate-200 bg-white p-6">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h2 class="text-lg font-bold text-slate-900">チャート（調整後価格）</h2>
                <div class="flex flex-wrap gap-4 text-sm" data-ma-toggles></div>
            </div>
            <p class="mt-1 text-xs text-slate-500">
                薄い部分は開始日より前の遡り期間です。▲ 買い、▼ 売り、● 上場廃止決済。マーカーのある日にカーソルを合わせる（タップする）と内容を表示し、クリックするとその日の「日ごとの様子」（その前の営業日の判断の順位）を開きます。
            </p>
            @if ($chartData['candles'] === [])
                <p class="mt-4 text-sm text-slate-600">この期間の株価データがありません。</p>
            @endif
            @if ($markDate)
                <p class="mt-1 text-xs text-blue-700">青い縦の点線は、結果詳細で見ていた日（{{ Format::date($markDate) }}）です。</p>
            @endif
            <div class="relative mt-4">
                <div id="stock-chart" class="h-[28rem] w-full" data-mark-date="{{ $markDate }}"></div>
                <div class="pointer-events-none absolute top-0 z-10 hidden h-[28rem] border-l-2 border-dashed border-blue-600" data-mark-line></div>
                <div id="stock-tooltip" class="pointer-events-none absolute left-2 top-2 z-10 hidden max-w-sm rounded-md border border-slate-200 bg-white/95 p-3 text-xs text-slate-700 shadow"></div>
            </div>
        </section>

        <section class="rounded-lg border border-slate-200 bg-white p-6">
            <h2 class="text-lg font-bold text-slate-900">この銘柄の取引</h2>
            @if ($pairs === [])
                <p class="mt-3 text-sm text-slate-600">この銘柄の取引はありません。</p>
            @else
                <div class="mt-3 overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="border-b border-slate-200 whitespace-nowrap text-slate-500">
                            <tr>
                                <th class="px-2 py-2 text-right font-medium">No</th>
                                <th class="px-2 py-2 font-medium">買付日</th>
                                <th class="px-2 py-2 text-right font-medium">買ったときの順位・点数</th>
                                <th class="px-2 py-2 text-right font-medium">買付価格</th>
                                <th class="px-2 py-2 text-right font-medium">株数</th>
                                <th class="px-2 py-2 font-medium">売却日</th>
                                <th class="px-2 py-2 text-right font-medium">売却価格</th>
                                <th class="px-2 py-2 text-right font-medium">取引損益</th>
                                <th class="px-2 py-2 font-medium">売却理由</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @foreach ($pairs as $pair)
                                <tr>
                                    <td class="px-2 py-2 text-right text-slate-500">{{ $pair['no'] }}</td>
                                    <td class="px-2 py-2 whitespace-nowrap"><a href="{{ $pair['buy_day_url'] }}" class="text-blue-700 underline-offset-2 hover:underline" title="この日の「日ごとの様子」（買いを決めた日の順位）を開く">{{ Format::date($pair['buy']->execution_date) }}</a></td>
                                    <td class="px-2 py-2 text-right whitespace-nowrap">{{ $pair['buy_rank'] !== null ? $pair['buy_rank'].' 位' : '' }}{{ $pair['buy_score'] !== null ? '／'.(($run->condition_snapshot['score_source'] ?? null) === 'turnover' ? number_format((float) $pair['buy_score']).' 円' : $pair['buy_score']) : '' }}</td>
                                    <td class="px-2 py-2 text-right">{{ Format::price($pair['buy']->price) }}</td>
                                    <td class="px-2 py-2 text-right">{{ number_format($pair['buy']->quantity) }}</td>
                                    @if ($pair['sell'])
                                        <td class="px-2 py-2 whitespace-nowrap"><a href="{{ $pair['sell_day_url'] }}" class="text-blue-700 underline-offset-2 hover:underline" title="この日の「日ごとの様子」（売りを決めた日の順位）を開く">{{ Format::date($pair['sell']->execution_date) }}</a>（{{ $pair['sell']->sideLabel() }}）</td>
                                        <td class="px-2 py-2 text-right">{{ Format::price($pair['sell']->price) }}</td>
                                        <td class="px-2 py-2 text-right whitespace-nowrap {{ Format::pnlClass($pair['sell']->pnl) }}">{{ Format::yen($pair['sell']->pnl, true) }}</td>
                                        <td class="px-2 py-2 text-slate-600">{{ app(\App\Services\Backtest\TradeReasonFormatter::class)->format($pair['sell']->side, $pair['sell']->reason) }}</td>
                                    @else
                                        <td class="px-2 py-2 text-slate-500" colspan="4">終了時点で保有中</td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            @if ($skipped !== [])
                <h3 class="mt-6 text-sm font-bold text-slate-900">見送り</h3>
                <ul class="mt-2 space-y-1 text-sm text-slate-600">
                    @foreach ($skipped as $trade)
                        <li>{{ Format::date($trade->execution_date) }}：{{ $trade->sideLabel() }}（約定価格がないため）</li>
                    @endforeach
                </ul>
            @endif
        </section>
    </div>
@endsection

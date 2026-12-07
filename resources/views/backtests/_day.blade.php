{{--
    結果詳細の「日ごとの様子」の中身（docs/04 §16）。DailyView::forDate() の結果 $day を表にする。
    画面を開いたときと、グラフのクリック・日付の切り替えのとき（BacktestController::day() が HTML の断片として返す）の両方で使う
--}}
@php
    $moveClass = fn (array $m) => match ($m['kind']) {
        'buy' => 'bg-blue-50 text-blue-800',
        'sell' => 'bg-amber-50 text-amber-800',
        'held' => 'bg-slate-100 text-slate-700',
        default => 'text-slate-500',
    };
@endphp
<div data-day-panel data-date="{{ $day['date'] }}">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h2 class="text-lg font-bold text-slate-900">{{ Format::date($day['date']) }} の約定</h2>
            <p class="text-xs text-slate-500">
                @if ($day['decision_date'])
                    順位と判定は、前営業日 {{ Format::date($day['decision_date']) }} の終値での判断です（買いも売りも、その判断でこの日に約定）。
                @else
                    この日は開始日なので、前営業日の判断はありません。
                @endif
            </p>
        </div>
        <div class="flex items-center gap-2 text-sm">
            <button type="button" class="rounded-md border border-slate-300 px-2 py-1 text-slate-700 hover:bg-slate-50 disabled:opacity-40" data-day-go="{{ $day['previous_date'] }}" @disabled($day['previous_date'] === null)>◀ 前の日</button>
            <input type="date" value="{{ $day['date'] }}" class="rounded-md border border-slate-300 px-2 py-1" data-day-input aria-label="日付">
            <button type="button" class="rounded-md border border-slate-300 px-2 py-1 text-slate-700 hover:bg-slate-50 disabled:opacity-40" data-day-go="{{ $day['next_date'] }}" @disabled($day['next_date'] === null)>次の日 ▶</button>
        </div>
    </div>

    <dl class="mt-3 grid grid-cols-2 gap-x-6 gap-y-1 text-sm sm:grid-cols-4">
        <div><dt class="text-slate-500">この日の損益（累積の増減）</dt><dd class="font-medium {{ Format::pnlClass($day['daily_pnl']) }}">{{ Format::yen($day['daily_pnl'], true) }}</dd></div>
        <div><dt class="text-slate-500">うち確定損益</dt><dd class="{{ Format::pnlClass($day['realized_change']) }}">{{ Format::yen($day['realized_change'], true) }}</dd></div>
        <div><dt class="text-slate-500">うち含み損益の増減</dt><dd class="{{ Format::pnlClass($day['unrealized_change']) }}">{{ Format::yen($day['unrealized_change'], true) }}</dd></div>
        <div><dt class="text-slate-500">この日の終わりの保有／空き枠</dt><dd>{{ $day['holding_count'] }} 銘柄／{{ $day['free_slots'] }}</dd></div>
    </dl>
    @if ($day['decision_date'])
        <p class="mt-2 text-sm text-slate-600">{{ Format::date($day['decision_date']) }} に買い条件を通った銘柄：{{ number_format($day['passed_count']) }} 件</p>
    @endif

    @if ($day['rows'] === [])
        <p class="mt-3 text-sm text-slate-600">この日に表示する銘柄はありません。</p>
    @else
        <div class="mt-2 max-h-[36rem] overflow-auto">
            <table class="w-full text-left text-sm">
                <thead class="sticky top-0 border-b border-slate-200 bg-white whitespace-nowrap text-slate-500">
                    <tr>
                        <th class="px-2 py-2 text-right font-medium">順位</th>
                        <th class="px-2 py-2 font-medium">銘柄</th>
                        <th class="px-2 py-2 text-right font-medium" title="並べ方：{{ $day['score_label'] ?? '' }}">点数<span class="block text-xs font-normal text-slate-400">{{ $day['score_label'] ?? '' }}</span></th>
                        @foreach ($day['periods'] as $period)
                            <th class="px-2 py-2 text-right font-medium">MA{{ $period }}</th>
                        @endforeach
                        @if ($day['uses_volume'])
                            <th class="px-2 py-2 text-right font-medium">出来高倍率</th>
                        @endif
                        @if ($day['uses_volatility'] ?? false)
                            <th class="px-2 py-2 text-right font-medium">値動き</th>
                        @endif
                        <th class="px-2 py-2 text-right font-medium">判断日の終値</th>
                        <th class="px-2 py-2 font-medium">この日の動き</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($day['rows'] as $row)
                        <tr class="{{ $row['rank'] === null && $row['held'] ? 'bg-rose-50/40' : '' }}">
                            <td class="px-2 py-2 text-right whitespace-nowrap">{{ $row['rank'] === null ? '圏外' : $row['rank'].' 位' }}</td>
                            <td class="px-2 py-2"><a href="{{ route('backtests.stock', [$run, $row['code'], 'date' => $day['date']]) }}" class="hover:underline">{{ substr($row['code'], 0, 4) }} {{ $row['name'] }}</a></td>
                            <td class="px-2 py-2 text-right">{{ ($row['score'] ?? null) === null ? '' : (($day['score_is_yen'] ?? false) ? number_format((float) $row['score']).' 円' : $row['score']) }}</td>
                            @foreach ($day['periods'] as $period)
                                <td class="px-2 py-2 text-right whitespace-nowrap">{{ isset($row['rates'][$period]) ? Format::rate($row['rates'][$period]) : '' }}</td>
                            @endforeach
                            @if ($day['uses_volume'])
                                <td class="px-2 py-2 text-right">{{ $row['volume_ratio'] === null ? '' : $row['volume_ratio'].' 倍' }}</td>
                            @endif
                            @if ($day['uses_volatility'] ?? false)
                                <td class="px-2 py-2 text-right">{{ ($row['volatility'] ?? null) === null ? '' : $row['volatility'].'%' }}</td>
                            @endif
                            <td class="px-2 py-2 text-right">{{ $row['decision_close'] === null ? '' : Format::price($row['decision_close']) }}</td>
                            <td class="px-2 py-2">
                                @foreach ($row['moves'] as $move)
                                    <div class="whitespace-nowrap">
                                        <span class="rounded px-1.5 py-0.5 text-xs font-medium {{ $moveClass($move) }}">{{ $move['label'] }}@if (($move['no'] ?? null) !== null) No.{{ $move['no'] }}@endif</span>
                                        @if (isset($move['price']))
                                            <span class="ml-1">{{ Format::price($move['price']) }} 円{{ isset($move['quantity']) ? ' × '.number_format($move['quantity']).' 株' : '' }}</span>
                                        @endif
                                        @if ($move['pnl'] !== null)
                                            <span class="ml-1 {{ Format::pnlClass($move['pnl']) }}">{{ $move['kind'] === 'held' ? '含み ' : '' }}{{ Format::yen($move['pnl'], true) }}</span>
                                        @endif
                                        @if ($move['detail'] !== '')
                                            <span class="ml-1 text-xs text-slate-500">{{ $move['detail'] }}</span>
                                        @endif
                                    </div>
                                @endforeach
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if ($day['truncated'])
            <p class="mt-2 text-sm text-slate-600">
                保有中・約定のあった銘柄と、上位 {{ \App\Services\Backtest\DailyView::DEFAULT_LIMIT }} 件までを表示しています（全 {{ number_format($day['total_rows']) }} 件）。
                <button type="button" class="ml-1 text-slate-900 underline" data-day-all>すべて表示</button>
            </p>
        @endif
    @endif
    <p class="mt-2 text-xs text-slate-500">「圏外」は、前営業日の判断で買い条件を通らなかった保有銘柄です（表のいちばん上にまとめています）。含み損益はこの日の終値で計算しています。</p>
</div>

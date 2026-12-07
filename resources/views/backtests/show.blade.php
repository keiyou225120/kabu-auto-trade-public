{{--
    バックテスト結果詳細（S7、docs/04 §9）。
    累積損益グラフ（Chart.js）と、日付での絞り込み・銘柄検索は resources/js/backtest-result.js が行う。
--}}
@extends('layouts.app')

@section('title', $run->condition_name.' の結果')
@section('heading', 'バックテスト結果')

@section('content')
    <div class="space-y-6">
        {{-- 1. ヘッダー --}}
        <section class="rounded-lg border border-slate-200 bg-white p-6">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 class="text-xl font-bold text-slate-900">
                        {{ $run->condition_name }}
                        @if ($run->isConditionDeleted())
                            <span class="ml-1 rounded bg-slate-100 px-1.5 py-0.5 text-xs font-normal text-slate-500">売買ルールは削除済み</span>
                        @endif
                    </h2>
                    <p class="mt-1 text-sm text-slate-600">
                        期間 {{ Format::date($run->start_date) }}〜{{ Format::date($run->end_date) }}
                        ／ 対象 {{ $run->target_label ?? '—' }}
                        ／ 実行日時 {{ $run->created_at->format('Y-m-d H:i') }}
                    </p>
                </div>
                <div class="flex items-center gap-2">
                    @include('backtests._favorite_button', ['run' => $run])
                    @include('backtests._status_badge', ['status' => $run->status, 'label' => $run->statusLabel()])
                </div>
            </div>

            @if (! $run->isCompleted())
                <p class="mt-4 text-sm text-slate-700">
                    @if ($run->isActive())
                        まだ実行中です。<a href="{{ route('backtests.create', ['run' => $run->id]) }}" class="underline">実行状況</a>を確認してください。
                    @else
                        この実行は{{ $run->statusLabel() }}したため、結果は保存されていません。{{ $run->error_message ? '（'.$run->error_message.'）' : '' }}
                    @endif
                </p>
            @else
                @php
                    $card = 'rounded-md bg-slate-50 px-3 py-2';
                    $dt = 'text-xs text-slate-500';
                    $dd = 'mt-1 text-base font-bold whitespace-nowrap';
                    $dd2 = 'mt-0.5 text-xs text-slate-500';
                    $drawdown = $stats['max_drawdown'];
                @endphp
                <dl class="mt-5 grid gap-3 sm:grid-cols-3 lg:grid-cols-6">
                    @foreach (['累積損益' => $run->final_cumulative_pnl, '確定損益' => $run->realized_pnl, '評価損益' => $run->unrealized_pnl] as $label => $value)
                        <div class="{{ $card }}">
                            <dt class="{{ $dt }}">{{ $label }}</dt>
                            <dd class="{{ $dd }} {{ Format::pnlClass($value) }}">{{ Format::yen($value, true) }}</dd>
                        </div>
                    @endforeach
                    <div class="{{ $card }}">
                        <dt class="{{ $dt }}">利益の合計</dt>
                        <dd class="{{ $dd }} {{ Format::pnlClass($stats['gross_profit']) }}">{{ Format::yen($stats['gross_profit'], true) }}</dd>
                    </div>
                    <div class="{{ $card }}">
                        <dt class="{{ $dt }}">損失の合計</dt>
                        <dd class="{{ $dd }} {{ Format::pnlClass($stats['gross_loss']) }}">{{ Format::yen($stats['gross_loss'], true) }}</dd>
                    </div>
                    <div class="{{ $card }}">
                        <dt class="{{ $dt }}">PF（利益 ÷ 損失）</dt>
                        <dd class="{{ $dd }} text-slate-900">{{ $stats['profit_factor'] ?? '—' }}</dd>
                        @if ($stats['profit_factor'] === null)
                            <dd class="{{ $dd2 }}">損失がないため計算できません</dd>
                        @endif
                    </div>
                    <div class="{{ $card }}">
                        <dt class="{{ $dt }}">勝率</dt>
                        <dd class="{{ $dd }} text-slate-900">{{ $stats['win_rate'] === null ? '—' : $stats['win_rate'].'%' }}</dd>
                        <dd class="{{ $dd2 }}">{{ number_format($stats['win_count']) }} 勝 {{ number_format($stats['loss_count']) }} 敗{{ $stats['draw_count'] ? ' '.number_format($stats['draw_count']).' 分' : '' }}（取引 {{ number_format($stats['closed_count']) }} 回）</dd>
                    </div>
                    <div class="{{ $card }}">
                        <dt class="{{ $dt }}">平均利益（勝ちの平均）</dt>
                        <dd class="{{ $dd }} {{ Format::pnlClass($stats['average_win']) }}">{{ $stats['average_win'] === null ? '—' : Format::yen($stats['average_win'], true) }}</dd>
                    </div>
                    <div class="{{ $card }}">
                        <dt class="{{ $dt }}">平均損失（負けの平均）</dt>
                        <dd class="{{ $dd }} {{ Format::pnlClass($stats['average_loss']) }}">{{ $stats['average_loss'] === null ? '—' : Format::yen($stats['average_loss'], true) }}</dd>
                    </div>
                    <div class="{{ $card }} sm:col-span-2">
                        <dt class="{{ $dt }}">最大ドローダウン（累積損益が途中で一番減った額）</dt>
                        <dd class="{{ $dd }} {{ bccomp($drawdown['amount'], '0', 6) > 0 ? 'text-blue-700' : 'text-slate-900' }}">{{ bccomp($drawdown['amount'], '0', 6) > 0 ? '−'.Format::yen($drawdown['amount']) : '0 円' }}</dd>
                        @if ($drawdown['bottom_date'])
                            <dd class="{{ $dd2 }}">{{ $drawdown['peak_date'] ? Format::date($drawdown['peak_date']) : '開始時' }} の最高値から {{ Format::date($drawdown['bottom_date']) }} まで</dd>
                        @endif
                    </div>
                </dl>

                {{-- 使ったお金に対する成績・取引の中身（docs/03 §4.1、2026-10-31 追加） --}}
                @php
                    $reasonLabels = [
                        'A' => 'A：順位', 'B' => 'B：MA 変化率', 'C' => 'C：MA の上下', 'D' => 'D：トレーリング', 'E' => 'E：時間切れ',
                        'F_take' => 'F：利確', 'F_stop' => 'F：損切り', 'delist' => '上場廃止',
                    ];
                    $days = fn ($value) => $value === null ? '—' : $value.' 日';
                @endphp
                <h3 class="mt-6 text-sm font-bold text-slate-900">使ったお金に対する成績</h3>
                <dl class="mt-2 grid gap-3 sm:grid-cols-3 lg:grid-cols-6">
                    <div class="{{ $card }}">
                        <dt class="{{ $dt }}">使ったお金</dt>
                        <dd class="{{ $dd }} text-slate-900">{{ Format::yen($stats['capital_used']) }}</dd>
                        <dd class="{{ $dd2 }}">同時に持った株の買付額の合計の最大</dd>
                    </div>
                    <div class="{{ $card }}">
                        <dt class="{{ $dt }}">利回り</dt>
                        <dd class="{{ $dd }} {{ Format::pnlClass($stats['return_rate']) }}">{{ Format::percent($stats['return_rate']) }}</dd>
                        <dd class="{{ $dd2 }}">累積損益 ÷ 使ったお金</dd>
                    </div>
                    <div class="{{ $card }}">
                        <dt class="{{ $dt }}">月あたり利回り</dt>
                        <dd class="{{ $dd }} {{ Format::pnlClass($stats['monthly_return']) }}">{{ Format::percent($stats['monthly_return']) }}</dd>
                        <dd class="{{ $dd2 }}">利回り ÷ {{ number_format($stats['business_days']) }} 営業日 × 20。対象の平均との差なら {{ Format::percent($stats['monthly_target_excess']) }}</dd>
                    </div>
                    @php
                        [$bandMin, $bandMax] = $stats['price_band'];
                        $band = '株価 '.($bandMin !== null ? number_format($bandMin) : '0').'〜'.number_format($bandMax).' 円';
                    @endphp
                    <div class="{{ $card }}">
                        <dt class="{{ $dt }}">対象の平均の上昇率</dt>
                        <dd class="{{ $dd }} {{ Format::pnlClass($stats['target_rate']) }}">{{ Format::percent($stats['target_rate']) }}</dd>
                        <dd class="{{ $dd2 }}">{{ $run->target_label }}・同じ期間の {{ number_format($stats['target_count']) }} 銘柄の等金額平均</dd>
                    </div>
                    <div class="{{ $card }}">
                        <dt class="{{ $dt }}">対象の平均との差</dt>
                        <dd class="{{ $dd }} {{ Format::pnlClass($stats['target_excess']) }}">{{ Format::percent($stats['target_excess']) }}</dd>
                        <dd class="{{ $dd2 }}">利回り − 対象の平均</dd>
                    </div>
                    <div class="{{ $card }}">
                        <dt class="{{ $dt }}">対象の平均（{{ $band }}）</dt>
                        <dd class="{{ $dd }} {{ Format::pnlClass($stats['target_band_rate']) }}">{{ Format::percent($stats['target_band_rate']) }}</dd>
                        <dd class="{{ $dd2 }}">開始日の終値が範囲内の {{ number_format($stats['target_band_count']) }} 銘柄</dd>
                    </div>
                    <div class="{{ $card }}">
                        <dt class="{{ $dt }}">対象の平均（株価の範囲）との差</dt>
                        <dd class="{{ $dd }} {{ Format::pnlClass($stats['target_band_excess']) }}">{{ Format::percent($stats['target_band_excess']) }}</dd>
                        <dd class="{{ $dd2 }}">利回り − 対象の平均（{{ $band }}）</dd>
                    </div>
                    <div class="{{ $card }}">
                        <dt class="{{ $dt }}">参考：プライム平均の上昇率</dt>
                        <dd class="{{ $dd }} {{ Format::pnlClass($stats['market_rate']) }}">{{ Format::percent($stats['market_rate']) }}</dd>
                        <dd class="{{ $dd2 }}">{{ number_format($stats['market_count']) }} 銘柄の等金額平均</dd>
                    </div>
                    <div class="{{ $card }}">
                        <dt class="{{ $dt }}">参考：プライム平均との差</dt>
                        <dd class="{{ $dd }} {{ Format::pnlClass($stats['excess_rate']) }}">{{ Format::percent($stats['excess_rate']) }}</dd>
                        <dd class="{{ $dd2 }}">利回り − プライム平均</dd>
                    </div>
                    <div class="{{ $card }} sm:col-span-2">
                        <dt class="{{ $dt }}">上位 {{ \App\Domain\Backtest\PerformanceStats::TOP_WINS }} 回の勝ちを除いた損益</dt>
                        <dd class="{{ $dd }} {{ Format::pnlClass($stats['pnl_without_top_wins']) }}">{{ Format::yen($stats['pnl_without_top_wins'], true) }}</dd>
                        <dd class="{{ $dd2 }}">累積損益から、利益の大きい {{ $stats['top_wins_count'] }} 回（{{ Format::yen($stats['top_wins_total'], true) }}）を引いた額</dd>
                    </div>
                    <div class="{{ $card }}">
                        <dt class="{{ $dt }}">平均保有日数</dt>
                        <dd class="{{ $dd }} text-slate-900">{{ $days($stats['average_holding_days']) }}</dd>
                        <dd class="{{ $dd2 }}">勝ち {{ $days($stats['average_holding_days_win']) }}／負け {{ $days($stats['average_holding_days_loss']) }}</dd>
                    </div>
                    <div class="{{ $card }}">
                        <dt class="{{ $dt }}">最大連敗数</dt>
                        <dd class="{{ $dd }} text-slate-900">{{ number_format($stats['max_losing_streak']) }} 回</dd>
                    </div>
                    <div class="{{ $card }} sm:col-span-2">
                        <dt class="{{ $dt }}">枠がいっぱいで買えなかった件数</dt>
                        <dd class="{{ $dd }} text-slate-900">{{ $stats['missed_buy_count'] === null ? '—' : number_format($stats['missed_buy_count']).' 件' }}</dd>
                        <dd class="{{ $dd2 }}">{{ $stats['missed_buy_count'] === null ? 'この機能を入れる前に実行した結果です' : '銘柄 × 日の件数（'.number_format($stats['missed_buy_days']).' 日で発生）' }}</dd>
                    </div>
                    <div class="{{ $card }} sm:col-span-2">
                        <dt class="{{ $dt }}">トレーリングの売値が線を下回った平均</dt>
                        <dd class="{{ $dd }} {{ Format::pnlClass($stats['trailing_gap_average']) }}">{{ Format::percent($stats['trailing_gap_average']) }}</dd>
                        <dd class="{{ $dd2 }}">D で売った {{ number_format($stats['trailing_count']) }} 回の（売値 − 線）÷ 線</dd>
                    </div>
                </dl>

                @if ($stats['by_reason'] !== [])
                    <h3 class="mt-6 text-sm font-bold text-slate-900">売った理由ごと</h3>
                    <table class="mt-2 w-full max-w-xl text-left text-sm">
                        <thead class="border-b border-slate-200 text-slate-500">
                            <tr><th class="py-2 font-medium">理由</th><th class="py-2 text-right font-medium">件数</th><th class="py-2 text-right font-medium">平均損益</th><th class="py-2 text-right font-medium">損益の合計</th></tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @foreach ($stats['by_reason'] as $key => $row)
                                <tr>
                                    <td class="py-2">{{ $reasonLabels[$key] ?? $key }}</td>
                                    <td class="py-2 text-right">{{ number_format($row['count']) }}</td>
                                    <td class="py-2 text-right {{ Format::pnlClass($row['average']) }}">{{ Format::yen($row['average'], true) }}</td>
                                    <td class="py-2 text-right {{ Format::pnlClass($row['total']) }}">{{ Format::yen($row['total'], true) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    <p class="mt-1 text-xs text-slate-500">1 回の売りで複数の理由が同時に成立したときは、それぞれの理由に 1 件ずつ数えます（件数の合計が取引回数より多くなることがあります）。</p>
                @endif

                <p class="mt-3 text-xs text-slate-500">手数料・税金・配当は含みません。過去データでの検証結果であり、将来の利益を保証するものではありません。</p>

                {{-- CSV 出力（銘柄ごとの判断と売買の結果）。作成はジョブで行い、resources/js/backtest-export.js が進み具合を表示する --}}
                <div class="mt-4 flex flex-wrap items-center gap-3 rounded-md border border-slate-200 px-4 py-3 text-sm" data-export
                     data-start-url="{{ route('backtests.export.start', $run) }}" data-status-url="{{ route('backtests.export.status', $run) }}">
                    <button type="button" class="rounded-md bg-slate-900 px-3 py-1.5 font-medium text-white hover:bg-slate-700 disabled:cursor-not-allowed disabled:bg-slate-300" data-export-button>CSV を作成</button>
                    <a href="#" class="hidden rounded-md border border-slate-300 px-3 py-1.5 font-medium text-slate-800 hover:bg-slate-50" data-export-download>CSV をダウンロード</a>
                    <span class="text-slate-600" data-export-status>判断日ごとにスクリーニングを通った全銘柄と、買い・売りの結果を 1 行ずつ出力します（Excel で開けます）。</span>
                    <span class="hidden w-full text-xs text-amber-800" data-export-warning></span>
                </div>

                <details class="mt-4">
                    <summary class="cursor-pointer text-sm font-medium text-slate-700">売買ルールを表示（実行時のスナップショット）</summary>
                    <div class="mt-4">
                        @include('conditions._details', ['condition' => $condition])
                    </div>
                </details>
            @endif
        </section>

        @if ($run->isCompleted())
            {{-- 2. 累積損益グラフ --}}
            <section class="rounded-lg border border-slate-200 bg-white p-6">
                <h2 class="text-lg font-bold text-slate-900">累積損益</h2>
                <p class="mt-1 text-xs text-slate-500">実線が累積損益（確定＋評価）、点線が確定損益です。2 本の差が、その日に持っている株の含み損益です。点にカーソルを合わせる（タップする）と、その日の値とイベント件数を表示します。クリックすると、下の表をその日の約定に切り替えます（表示中の日は縦線で示します）。</p>
                <div class="relative mt-4 h-72">
                    <canvas id="pnl-chart" aria-label="累積損益の折れ線グラフ" role="img"></canvas>
                </div>
            </section>

            {{-- 3. 日ごとの様子（その日の約定と、前営業日の判断の順位）。開いたら最終日を読み込み、グラフのクリックで切り替える --}}
            <section class="rounded-lg border border-slate-200 bg-white p-6" id="day">
                <div data-day-container data-url="{{ route('backtests.day', [$run, '__DATE__']) }}" data-initial="{{ preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) request('day')) ? request('day') : $run->end_date }}">
                    <p class="text-sm text-slate-500" data-day-loading>読み込み中…</p>
                </div>
            </section>

            {{-- 4. 売買イベント一覧（サーバー側で絞り込み・並び替え・50 件ずつのページ分け） --}}
            <section class="rounded-lg border border-slate-200 bg-white p-6" id="events">
                <div class="flex flex-wrap items-end justify-between gap-3">
                    <h2 class="text-lg font-bold text-slate-900">売買イベント</h2>
                    <form method="GET" action="{{ route('backtests.show', $run) }}#events" class="flex flex-wrap items-end gap-3 text-sm">
                        @if ($filters['sort'])
                            <input type="hidden" name="sort" value="{{ $filters['sort'] }}">
                            <input type="hidden" name="dir" value="{{ $filters['dir'] }}">
                        @endif
                        <label>
                            <span class="block text-slate-500">約定日</span>
                            <input type="date" name="date" value="{{ $filters['date'] }}" class="mt-1 rounded-md border border-slate-300 px-3 py-1.5">
                        </label>
                        <label>
                            <span class="block text-slate-500">銘柄名・コード・No</span>
                            <input type="search" name="q" value="{{ $filters['q'] }}" class="mt-1 rounded-md border border-slate-300 px-3 py-1.5" placeholder="例：トヨタ、7203、#37">
                        </label>
                        <button type="submit" class="rounded-md bg-slate-900 px-3 py-1.5 font-medium text-white hover:bg-slate-700">絞り込む</button>
                        <a href="{{ route('backtests.show', $run) }}#events" class="rounded-md px-3 py-1.5 text-slate-600 hover:bg-slate-100">解除</a>
                    </form>
                </div>
                <p class="mt-2 text-sm text-slate-600">
                    {{ number_format($events->total()) }} 件
                    @if ($events->total() > 0)
                        （{{ number_format($events->firstItem()) }}〜{{ number_format($events->lastItem()) }} 件目を表示）
                    @endif
                </p>
                <div class="mt-2 overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="border-b border-slate-200 bg-white whitespace-nowrap text-slate-500">
                            <tr>
                                <th class="px-2 py-2 text-right font-medium" title="この結果の中の取引の番号。売りは対応する買いと同じ番号">No</th>
                                <th class="px-2 py-2 font-medium"><x-sort-link key="execution_date" label="約定日" fragment="events" /></th>
                                <th class="px-2 py-2 text-right font-medium"><x-sort-link key="holding_days" label="保有日数" fragment="events" /></th>
                                <th class="px-2 py-2 font-medium"><x-sort-link key="code" label="銘柄" fragment="events" /></th>
                                <th class="px-2 py-2 font-medium"><x-sort-link key="side" label="区分" fragment="events" /></th>
                                <th class="px-2 py-2 text-right font-medium"><x-sort-link key="quantity" label="株数" fragment="events" /></th>
                                <th class="px-2 py-2 text-right font-medium"><x-sort-link key="price" label="約定価格" fragment="events" /></th>
                                <th class="px-2 py-2 text-right font-medium"><x-sort-link key="pnl" label="取引損益" fragment="events" /></th>
                                <th class="px-2 py-2 font-medium"><x-sort-link key="reason" label="判断理由" fragment="events" /></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @forelse ($events as $event)
                                <tr>
                                    <td class="px-2 py-2 text-right whitespace-nowrap">@if ($event['no'] !== null)<a href="{{ route('backtests.show', [$run, 'q' => '#'.$event['no']]) }}#events" class="text-slate-500 underline-offset-2 hover:underline" title="この No の買いと売りだけを出す">{{ $event['no'] }}</a>@endif</td>
                                    <td class="px-2 py-2 whitespace-nowrap">{{ Format::date($event['execution_date']) }}</td>
                                    <td class="px-2 py-2 text-right whitespace-nowrap">{{ $event['holding_days'] === null ? '' : $event['holding_days'].' 日' }}</td>
                                    <td class="px-2 py-2">
                                        <a href="{{ $event['stock_url'] }}" class="text-slate-900 underline-offset-2 hover:underline">{{ substr($event['code'], 0, 4) }} {{ $event['name'] }}</a>
                                    </td>
                                    <td class="px-2 py-2 whitespace-nowrap">{{ $event['side_label'] }}</td>
                                    <td class="px-2 py-2 text-right">{{ number_format($event['quantity']) }}</td>
                                    <td class="px-2 py-2 text-right">{{ Format::price($event['price']) }}</td>
                                    <td class="px-2 py-2 text-right whitespace-nowrap {{ Format::pnlClass($event['pnl']) }}">{{ $event['pnl'] === null ? '' : Format::yen($event['pnl'], true) }}</td>
                                    <td class="px-2 py-2 text-slate-600">{{ $event['reason'] }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="9" class="px-2 py-4 text-slate-500">条件に合う売買イベントはありません。</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <div class="mt-4">{{ $events->fragment('events')->links() }}</div>
                <p class="mt-2 text-xs text-slate-500">No は、この結果の中の取引の番号です（買いの約定順。売りは対応する買いと同じ番号、見送りは空欄）。No を押すか、検索欄に「#37」と入れると、その No の買いと売りだけを出します。保有日数は、買いの約定日から売りの約定日までの営業日数です（買い・見送りの行は空欄）。判断日は個別銘柄チャートのマーカーで確認できます。</p>
            </section>

            <script type="application/json" id="pnl-data">@json($chart)</script>
            @push('scripts')
                @vite(['resources/js/backtest-result.js', 'resources/js/backtest-export.js'])
            @endpush
        @endif
    </div>
@endsection

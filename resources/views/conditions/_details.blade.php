{{-- 条件の内容（読み取り専用）。条件詳細と、バックテスト結果の「実行時の条件」で共用する --}}
@php
    $timings = \App\Models\SimulationCondition::TIMINGS;
    $dt = 'text-sm text-slate-500';
    $dd = 'mt-1 text-sm text-slate-900';
    $rate = fn ($value) => $value.' %';
    $lineLabel = fn ($line) => \App\Models\SimulationCondition::lineLabel($line);
    $score = ['score_source' => $condition->score_source ?? 'ma_rate', 'score_period' => $condition->score_period, 'score_order' => $condition->score_order ?? 'desc'];
    // 評価係数を使うのは、並べ方が「MA 上昇率 × 評価係数の合計」のときだけ
    $usesWeights = $score['score_source'] === \App\Domain\Backtest\BacktestCondition::SCORE_MA_RATE;
@endphp

    <div class="space-y-6">
        <section class="rounded-lg border border-slate-200 bg-white p-6">
            <h2 class="text-lg font-bold text-slate-900">基本</h2>
            <dl class="mt-4 grid gap-4 sm:grid-cols-3">
                <div><dt class="{{ $dt }}">運用金額</dt><dd class="{{ $dd }}">{{ number_format($condition->capital) }} 円</dd></div>
                <div><dt class="{{ $dt }}">目標保有銘柄数</dt><dd class="{{ $dd }}">{{ number_format($condition->target_holdings) }}</dd></div>
                <div><dt class="{{ $dt }}">1 銘柄あたりの予算</dt><dd class="{{ $dd }}">{{ number_format($condition->budgetPerStock()) }} 円</dd></div>
                <div><dt class="{{ $dt }}">株価上限</dt><dd class="{{ $dd }}">{{ number_format($condition->price_max) }} 円以下（最大値 {{ number_format($condition->maxPriceLimit()) }} 円）</dd></div>
                <div><dt class="{{ $dt }}">株価下限</dt><dd class="{{ $dd }}">{{ $condition->price_min !== null ? number_format($condition->price_min).' 円以上' : 'なし' }}</dd></div>
                <div><dt class="{{ $dt }}">株価の範囲の当て方</dt><dd class="{{ $dd }}">{{ \App\Models\SimulationCondition::PRICE_FILTERS[$condition->price_filter ?? 'after_adjusted'] ?? '' }}{{ $condition->hold_over_max ? '（持っている株は上限を超えても持ち続ける）' : '' }}</dd></div>
                <div><dt class="{{ $dt }}">判断の日</dt><dd class="{{ $dd }}">{{ \App\Models\SimulationCondition::DECISION_FREQUENCIES[$condition->decision_frequency ?? 'daily'] ?? '' }}</dd></div>
                <div><dt class="{{ $dt }}">外す（足切り）</dt><dd class="{{ $dd }}">{{ ($condition->cut_factors ?? []) === [] ? 'なし' : implode('・', array_map(fn ($f) => \App\Models\SimulationCondition::CUT_FACTORS[$f] ?? $f, $condition->cut_factors)).' のどれかで '.((float) $condition->cut_pct + 0).'%（市場全体の営業日で数える）' }}</dd></div>
                <div><dt class="{{ $dt }}">余ったお金で株数を足す</dt><dd class="{{ $dd }}">{{ $condition->fill_cash ? 'する（判断日の終値で見積もる）' : 'しない' }}</dd></div>
                <div><dt class="{{ $dt }}">買い約定タイミング</dt><dd class="{{ $dd }}">{{ $timings[$condition->buy_timing] }}</dd></div>
                <div><dt class="{{ $dt }}">売り約定タイミング</dt><dd class="{{ $dd }}">{{ $timings[$condition->sell_timing] }}</dd></div>
                <div class="sm:col-span-3"><dt class="{{ $dt }}">メモ</dt><dd class="{{ $dd }} whitespace-pre-line">{{ $condition->memo ?: '-' }}</dd></div>
            </dl>
        </section>

        <section class="rounded-lg border border-slate-200 bg-white p-6">
            <h2 class="text-lg font-bold text-slate-900">買い条件</h2>
            <table class="mt-4 w-full max-w-xl text-left text-sm">
                <thead class="border-b border-slate-200 text-slate-500">
                    <tr><th class="py-2 font-medium">MA 期間</th><th class="py-2 font-medium">上昇率</th><th class="py-2 font-medium">評価係数</th></tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($condition->buy_mas as $ma)
                        @php
                            $min = $ma['min_rate'] ?? null;
                            $max = $ma['max_rate'] ?? null;
                            $band = implode('、', array_filter([$min !== null ? $rate($min).' 以上' : null, $max !== null ? $rate($max).' 未満' : null])) ?: '下限・上限なし';
                        @endphp
                        <tr><td class="py-2">{{ $ma['period'] }} 日</td><td class="py-2">{{ $band }}</td><td class="py-2">{{ $usesWeights ? $ma['weight'] : '－' }}</td></tr>
                    @endforeach
                </tbody>
            </table>
            <dl class="mt-6 grid gap-4 sm:grid-cols-3">
                <div>
                    <dt class="{{ $dt }}">上下関係</dt>
                    <dd class="{{ $dd }}">
                        @forelse ($condition->buy_relations as $relation)
                            <div>{{ $lineLabel($relation['a']) }} ＞ {{ $lineLabel($relation['b']) }}</div>
                        @empty
                            なし
                        @endforelse
                    </dd>
                </div>
                <div>
                    <dt class="{{ $dt }}">上に抜けてから○日以内</dt>
                    <dd class="{{ $dd }}">
                        @forelse ($condition->buy_crosses ?? [] as $cross)
                            <div>{{ $lineLabel($cross['x']) }} が {{ $lineLabel($cross['y']) }} を上に抜けてから {{ $cross['days'] }} 日以内</div>
                        @empty
                            なし
                        @endforelse
                    </dd>
                </div>
                <div>
                    <dt class="{{ $dt }}">高値を初めて更新してから○日以内</dt>
                    <dd class="{{ $dd }}">{{ $condition->buy_breakout ? '終値が前の '.$condition->buy_breakout['period'].' 営業日の最高値を初めて上回ってから '.$condition->buy_breakout['days'].' 日以内' : 'なし' }}</dd>
                </div>
                <div>
                    <dt class="{{ $dt }}">出来高倍率</dt>
                    <dd class="{{ $dd }}">
                        @if ($condition->buy_volume)
                            前の {{ $condition->buy_volume['period'] }} 営業日の平均と比べて{{ $condition->buy_volume['min_ratio'] !== null ? ' '.$condition->buy_volume['min_ratio'].' 倍以上' : '（絞り込みなし）' }}
                        @else
                            なし
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="{{ $dt }}">値動きの大きさ</dt>
                    <dd class="{{ $dd }}">
                        @if ($condition->buy_volatility ?? null)
                            直近 {{ $condition->buy_volatility['period'] }} 営業日の前日比の標準偏差が{{ $condition->buy_volatility['min'] !== null ? ' '.$condition->buy_volatility['min'].'% 以上' : '' }}{{ $condition->buy_volatility['max'] !== null ? ' '.$condition->buy_volatility['max'].'% 未満' : '' }}
                        @else
                            なし
                        @endif
                    </dd>
                </div>
                <div><dt class="{{ $dt }}">並べ方</dt><dd class="{{ $dd }}">{{ \App\Models\SimulationCondition::scoreLabel($score) }}</dd></div>
            </dl>
        </section>

        <section class="rounded-lg border border-slate-200 bg-white p-6">
            <h2 class="text-lg font-bold text-slate-900">売り条件</h2>
            <p class="mt-1 text-sm text-slate-600">グループ内は AND、グループ同士は OR で判定します。</p>
            <dl class="mt-4 grid gap-4 sm:grid-cols-3">
                <div>
                    <dt class="{{ $dt }}">A：順位</dt>
                    <dd class="{{ $dd }}">{{ $condition->sell_rank_enabled ? $condition->sell_rank_n.' 位より下、または圏外' : '使用しない' }}</dd>
                </div>
                <div>
                    <dt class="{{ $dt }}">B：MA 変化率</dt>
                    <dd class="{{ $dd }}">
                        @if ($condition->sell_ma_change_enabled)
                            @foreach ($condition->sell_ma_changes as $change)
                                <div>MA{{ $change['period'] }} の変化率 ≤ {{ $rate($change['threshold']) }}</div>
                            @endforeach
                        @else
                            使用しない
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="{{ $dt }}">C：MA 同士の上下関係</dt>
                    <dd class="{{ $dd }}">
                        @if ($condition->sell_cross_enabled)
                            @foreach ($condition->sell_crosses as $cross)
                                <div>MA{{ $cross['a'] }} ＜ MA{{ $cross['b'] }}</div>
                            @endforeach
                        @else
                            使用しない
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="{{ $dt }}">D：トレーリングストップ</dt>
                    <dd class="{{ $dd }}">{{ $condition->sell_trailing_enabled ? '最高値から '.$condition->sell_trailing_pct.' % 下がったら' : '使用しない' }}</dd>
                </div>
                <div>
                    <dt class="{{ $dt }}">E：時間切れ</dt>
                    <dd class="{{ $dd }}">{{ $condition->sell_time_enabled ? '買ってから '.$condition->sell_time_days.' 営業日' : '使用しない' }}</dd>
                </div>
                <div>
                    <dt class="{{ $dt }}">F：利確・損切り（日中）</dt>
                    <dd class="{{ $dd }}">
                        @if ($condition->sell_bracket_enabled)
                            <div>利確：{{ $condition->sell_take_profit_pct !== null ? '買値 ＋'.$condition->sell_take_profit_pct.' %' : 'なし' }}</div>
                            <div>損切り：{{ $condition->sell_stop_loss_pct !== null ? '買値 −'.$condition->sell_stop_loss_pct.' %' : 'なし' }}</div>
                        @else
                            使用しない
                        @endif
                    </dd>
                </div>
            </dl>
        </section>

    </div>


{{--
    条件の登録・編集フォーム（docs/04 §5）。create / edit の両方から読み込む。
    入力値は「エラーで戻ってきたときの入力（old）」→「保存済みの値」の順に使う。
    行を増減する部分は resources/js/conditions.js が <template> を複製して行を足す。
--}}
@php
    $value = fn (string $key) => old($key, $condition->{$key});
    $rows = fn (string $key) => old($key, $condition->{$key}) ?? [];
    $buyMas = $rows('buy_mas');
    $buyPeriods = array_values(array_filter(array_column($buyMas, 'period'), fn ($p) => $p !== null && $p !== ''));
    // 高値更新・出来高倍率は {period, days} などの 1 つの値で保存しているので、入力欄ごとに取り出す（未使用なら初期値を入れておく）
    $breakout = $condition->buy_breakout;
    $volume = $condition->buy_volume;
    $volatility = $condition->buy_volatility;
    // 並べ方（docs/02 §3.4）
    $scoreSource = $value('score_source') ?? \App\Domain\Backtest\BacktestCondition::SCORE_MA_RATE;
    $scorePeriod = (int) old('score_period', $condition->score_period);
    // 「その他の絞る条件」は、どれか 1 つでも使っていれば開いた状態で出す
    $otherOpen = $rows('buy_relations') !== [] || $rows('buy_crosses') !== []
        || old('buy_breakout_enabled', $breakout !== null) || old('buy_volume_enabled', $volume !== null) || old('buy_volatility_enabled', $volatility !== null)
        || $errors->hasAny(['buy_relations*', 'buy_crosses*', 'buy_breakout*', 'buy_volume*', 'buy_volatility*']);
    $input = 'w-full rounded-md border border-slate-300 px-3 py-2 text-sm focus:border-slate-500 focus:outline-none';
    $small = 'rounded-md border border-slate-300 px-3 py-2 text-sm focus:border-slate-500 focus:outline-none';
    $label = 'block text-sm font-medium text-slate-700';
    $addButton = 'rounded-md border border-slate-300 bg-white px-3 py-1.5 text-sm text-slate-700 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50';
    $removeButton = 'rounded-md px-2 py-1 text-sm text-red-600 hover:bg-red-50';
@endphp

@if ($errors->any())
    <div class="mb-6 rounded-lg border border-red-300 bg-red-50 p-4 text-sm text-red-800" role="alert">
        入力内容にエラーがあります。赤字の項目を直してから、もう一度保存してください。
    </div>
@endif

<form method="POST" action="{{ $action }}" class="space-y-6" data-condition-form novalidate>
    {{-- フォームの POST には CSRF トークンが必要。@csrf が隠し項目として埋め込む --}}
    @csrf
    @if ($method !== 'POST')
        {{-- HTML のフォームは GET/POST しか送れないため、PUT であることを隠し項目で伝える --}}
        @method($method)
    @endif

    {{-- 1. 基本 --}}
    <section class="rounded-lg border border-slate-200 bg-white p-6">
        <h2 class="text-lg font-bold text-slate-900">基本</h2>
        <div class="mt-4 grid gap-5 sm:grid-cols-2">
            <div class="sm:col-span-2">
                <label for="name" class="{{ $label }}">売買ルール名 <span class="text-red-600">*</span></label>
                <input id="name" name="name" type="text" maxlength="100" value="{{ $value('name') }}" class="mt-1 {{ $input }}">
                <x-field-error name="name" />
            </div>
            <div>
                <label for="capital" class="{{ $label }}">運用金額（円） <span class="text-red-600">*</span></label>
                <input id="capital" name="capital" type="number" min="1" step="1" value="{{ $value('capital') }}" class="mt-1 {{ $input }}" data-capital>
                <x-field-error name="capital" />
            </div>
            <div>
                <label for="target_holdings" class="{{ $label }}">目標保有銘柄数 <span class="text-red-600">*</span></label>
                <input id="target_holdings" name="target_holdings" type="number" min="1" step="1" value="{{ $value('target_holdings') }}" class="mt-1 {{ $input }}" data-holdings>
                <x-field-error name="target_holdings" />
            </div>
            <div class="sm:col-span-2 rounded-md bg-slate-50 px-4 py-3 text-sm text-slate-700">
                1 銘柄あたりの予算：<span class="font-bold" data-budget>-</span> 円
                <span class="ml-1 text-xs text-slate-500">（運用金額 ÷ 目標保有銘柄数、円未満切り捨て）</span>
            </div>
            <div>
                <label for="price_max" class="{{ $label }}">株価上限（円） <span class="text-red-600">*</span></label>
                <div class="mt-1 flex gap-2">
                    <input id="price_max" name="price_max" type="number" min="1" step="1" value="{{ $value('price_max') }}" class="{{ $input }}" data-price-max>
                    <button type="button" class="shrink-0 {{ $addButton }}" data-set-max-price>最大値にする</button>
                </div>
                <p class="mt-1 text-xs text-slate-500">最大値：<span data-max-price>-</span> 円（1 銘柄あたりの予算 ÷ 100）</p>
                <x-field-error name="price_max" />
            </div>
            <div>
                <label for="price_min" class="{{ $label }}">株価下限（円）</label>
                <input id="price_min" name="price_min" type="number" min="0" step="1" value="{{ $value('price_min') }}" class="mt-1 {{ $input }}">
                <x-field-error name="price_min" />
            </div>
            <div class="sm:col-span-2">
                <label for="price_filter" class="{{ $label }}">株価の範囲の当て方</label>
                <select id="price_filter" name="price_filter" class="mt-1 {{ $input }}">
                    @foreach (\App\Models\SimulationCondition::PRICE_FILTERS as $filter => $filterLabel)
                        <option value="{{ $filter }}" @selected(($value('price_filter') ?? 'after_adjusted') === $filter)>{{ $filterLabel }}</option>
                    @endforeach
                </select>
                <x-field-error name="price_filter" />
                <p class="mt-1 text-xs text-slate-500">今まで：買い条件で順位を付けた後に、調整後の終値で当て、条件外の銘柄は買わずに飛ばします（順位は変わりません）。並べる前に：判断日の調整前の終値（その日に実際に買う値段）で先に外し、残った銘柄だけで下位を数えて並べます。</p>
                <label class="mt-2 flex items-center gap-2 text-sm">
                    <input type="hidden" name="hold_over_max" value="0">
                    <input type="checkbox" name="hold_over_max" value="1" @checked($value('hold_over_max')) class="h-4 w-4"> 持っている株は上限を超えても持ち続ける
                </label>
                <x-field-error name="hold_over_max" />
                <p class="mt-1 text-xs text-slate-500">「並べる前に」のときだけ選べます。持っている株は、判断の日に株価の上限を超えていても並べる対象に残し、ほかの株と同じに足切り・順位を付けます（下限は当てます）。新しく買うのは範囲内の株だけです（2026-11-28）。</p>
            </div>
            <div>
                <label for="decision_frequency" class="{{ $label }}">判断の日</label>
                <select id="decision_frequency" name="decision_frequency" class="mt-1 {{ $input }}">
                    @foreach (\App\Models\SimulationCondition::DECISION_FREQUENCIES as $frequency => $frequencyLabel)
                        <option value="{{ $frequency }}" @selected(($value('decision_frequency') ?? 'daily') === $frequency)>{{ $frequencyLabel }}</option>
                    @endforeach
                </select>
                <x-field-error name="decision_frequency" />
                <p class="mt-1 text-xs text-slate-500">週末だけ・月末だけ：買いも売りの判定（A〜E）も、その週・その月の最後の営業日だけ行います。売り F（日中の利確・損切り）は毎日効きます。</p>
            </div>
            <div>
                <span class="{{ $label }}">外す（足切り）</span>
                <div class="mt-1 flex flex-wrap gap-x-4 gap-y-1 text-sm">
                    @php $cutFactors = old('cut_factors', $condition->cut_factors ?? []); @endphp
                    @foreach (\App\Models\SimulationCondition::CUT_FACTORS as $factor => $factorLabel)
                        <label><input type="checkbox" name="cut_factors[]" value="{{ $factor }}" @checked(in_array($factor, $cutFactors, true))> {{ $factorLabel }}</label>
                    @endforeach
                </div>
                <div class="mt-1 flex items-center gap-2 text-sm">
                    <input id="cut_pct" name="cut_pct" type="number" min="0" max="50" step="0.1" value="{{ $value('cut_pct') }}" class="w-24 {{ $input }}"> % を外す
                </div>
                <x-field-error name="cut_factors" />
                <x-field-error name="cut_pct" />
                <p class="mt-1 text-xs text-slate-500">選んだ物差しのどれか 1 つでも、対象の中で下から○% に入る銘柄を外します（値を出せない物差しでは外さない）。物差しは「市場全体の営業日」で数えます（MA は銘柄のデータがある日で数えるので、数え方が違います）。52 週高値への近さ＝終値 ÷ 直近 252 営業日の最高値 − 1、12-1 モメンタム＝21 営業日前 ÷ 252 営業日前 − 1、1 か月の上がり方＝終値 ÷ 21 営業日前 − 1。値動きの大きさ 60 日だけは逆に上から外します（直近 60 営業日の日々の騰落率の標準偏差。45 日分以上要る。2026-11-27）。</p>
            </div>
            <div>
                <span class="{{ $label }}">余ったお金</span>
                <label class="mt-1 flex items-center gap-2 text-sm">
                    <input type="hidden" name="fill_cash" value="0">
                    <input type="checkbox" name="fill_cash" value="1" @checked($value('fill_cash')) class="h-4 w-4"> 余ったお金で株数を足す
                </label>
                <x-field-error name="fill_cash" />
                <p class="mt-1 text-xs text-slate-500">買う銘柄と株数を決めた後、残りのお金で、その日に買う銘柄へ順位の順に 100 株ずつ、足せなくなるまで何周も足します。残りのお金と足す株の値段は、判断日の終値で見積もります（夕方には翌朝の始値が分からないため）。儲かると買う量も増えるので、複利の形になります。</p>
            </div>
            @foreach (['buy_timing' => '買い約定タイミング', 'sell_timing' => '売り約定タイミング'] as $field => $text)
                <div>
                    <label for="{{ $field }}" class="{{ $label }}">{{ $text }} <span class="text-red-600">*</span></label>
                    <select id="{{ $field }}" name="{{ $field }}" class="mt-1 {{ $input }}">
                        @foreach (\App\Models\SimulationCondition::TIMINGS as $timing => $timingLabel)
                            <option value="{{ $timing }}" @selected($value($field) === $timing)>{{ $timingLabel }}</option>
                        @endforeach
                    </select>
                    <x-field-error :name="$field" />
                </div>
            @endforeach
            <div class="sm:col-span-2">
                <label for="memo" class="{{ $label }}">メモ</label>
                <textarea id="memo" name="memo" rows="3" class="mt-1 {{ $input }}">{{ $value('memo') }}</textarea>
                <x-field-error name="memo" />
            </div>
        </div>
    </section>

    {{-- 2. 買い条件 --}}
    <section class="rounded-lg border border-slate-200 bg-white p-6">
        <h2 class="text-lg font-bold text-slate-900">買い条件（絞る条件）</h2>
        <p class="mt-1 text-sm text-slate-600">ここで決めた条件をすべて満たした銘柄が候補になります。候補の中で買う順番は、下の「並べ方」で決めます。</p>

        <h3 class="mt-4 text-sm font-bold text-slate-900">移動平均線（1〜{{ \App\Models\SimulationCondition::MAX_ROWS }} 本）</h3>
        <p class="mt-1 text-xs text-slate-500">MA 上昇率が 最低上昇率 以上・上限 未満の銘柄が通過します（どちらも空欄にでき、空欄はその側の制限なし）。評価係数は、並べ方が「MA 上昇率 × 評価係数の合計」のときだけ使います。</p>
        <x-field-error name="buy_mas" />
        <table class="mt-2 w-full text-left text-sm">
            <thead class="text-slate-500">
                <tr>
                    <th class="py-2 pr-3 font-medium">MA 期間（日）</th>
                    <th class="py-2 pr-3 font-medium">最低上昇率（%、任意）</th>
                    <th class="py-2 pr-3 font-medium">上限（%、任意）</th>
                    <th class="py-2 pr-3 font-medium" data-weight-cell>評価係数</th>
                    <th class="py-2"><span class="sr-only">操作</span></th>
                </tr>
            </thead>
            <tbody data-rows="buy-ma" data-max="{{ \App\Models\SimulationCondition::MAX_ROWS }}" data-min="1">
                @foreach ($buyMas as $key => $row)
                    @include('conditions._buy_ma_row', ['key' => $key, 'row' => $row])
                @endforeach
            </tbody>
        </table>
        <button type="button" class="mt-2 {{ $addButton }}" data-add-row="buy-ma">＋ 行を追加</button>

        <details class="mt-8 rounded-md border border-slate-200 px-4 py-3" @if ($otherOpen) open @endif>
        <summary class="cursor-pointer text-sm font-bold text-slate-900">その他の絞る条件（上下関係・抜け・高値更新・出来高倍率・値動きの大きさ）</summary>

        <h3 class="mt-4 text-sm font-bold text-slate-900">上下関係（任意）</h3>
        <p class="mt-1 text-xs text-slate-500">左 ＞ 右 のときだけ通過します（等しい場合は通過しません）。選べるのは株価（調整後終値）と、上で登録した MA です。</p>
        <x-field-error name="buy_relations" />
        <div data-rows="buy-relation" data-max="{{ \App\Models\SimulationCondition::MAX_BUY_PAIRS }}" data-min="0" class="mt-2 space-y-2">
            @foreach ($rows('buy_relations') as $key => $row)
                @include('conditions._pair_row', ['prefix' => 'buy_relations', 'key' => $key, 'row' => $row, 'operator' => '＞', 'periods' => $buyPeriods])
            @endforeach
        </div>
        <button type="button" class="mt-2 {{ $addButton }}" data-add-row="buy-relation">＋ 上下関係を追加</button>

        <h3 class="mt-8 text-sm font-bold text-slate-900">上に抜けてから○日以内（任意）</h3>
        <p class="mt-1 text-xs text-slate-500">
            左が右を下から上に抜けた日（前日は 左 ≦ 右、その日は 左 ＞ 右）が、判断日を含む直近○営業日の中にあり、判断日まで 左 ＞ 右 が続いているときだけ通過します。
            ○＝1 なら「判断日にちょうど抜けた」です。○は 1〜{{ \App\Models\SimulationCondition::MAX_CROSS_DAYS }} 日です。
        </p>
        <x-field-error name="buy_crosses" />
        <div data-rows="buy-cross" data-max="{{ \App\Models\SimulationCondition::MAX_BUY_PAIRS }}" data-min="0" class="mt-2 space-y-2">
            @foreach ($rows('buy_crosses') as $key => $row)
                @include('conditions._cross_row', ['key' => $key, 'row' => $row, 'periods' => $buyPeriods])
            @endforeach
        </div>
        <button type="button" class="mt-2 {{ $addButton }}" data-add-row="buy-cross">＋ 条件を追加</button>

        <h3 class="mt-8 text-sm font-bold text-slate-900">高値を初めて更新してから○日以内（任意）</h3>
        <div class="mt-2 rounded-md border border-slate-200 p-4">
            <label class="flex items-center gap-2 text-sm font-medium text-slate-900">
                <input type="checkbox" name="buy_breakout_enabled" value="1" @checked(old('buy_breakout_enabled', $breakout !== null)) class="h-4 w-4" data-group-toggle="buy-breakout">
                使う
            </label>
            <div class="mt-3" data-group="buy-breakout">
                <p class="text-xs text-slate-500">
                    「更新」＝判断日の終値が、その前の N 営業日の終値の最高値を上回ること。「初めて」＝前日は更新していないこと（一休みの日が挟まれば、次の更新がまた「初めて」）。
                    初めて更新した日が、判断日を含む直近○日の中にあれば通過します（その後に株価が下がっても外れません）。
                </p>
                <div class="mt-2 flex flex-wrap items-center gap-2 text-sm">
                    <label for="buy_breakout_period">終値が、その前の</label>
                    <input id="buy_breakout_period" name="buy_breakout_period" type="number" min="2" max="{{ \App\Models\SimulationCondition::MAX_WINDOW }}" step="1" value="{{ old('buy_breakout_period', $breakout['period'] ?? 20) }}" class="w-20 {{ $small }}">
                    <label for="buy_breakout_days">営業日の最高値を初めて上回ってから</label>
                    <input id="buy_breakout_days" name="buy_breakout_days" type="number" min="1" max="{{ \App\Models\SimulationCondition::MAX_CROSS_DAYS }}" step="1" value="{{ old('buy_breakout_days', $breakout['days'] ?? 3) }}" class="w-20 {{ $small }}">
                    日以内
                </div>
                <x-field-error name="buy_breakout_period" />
                <x-field-error name="buy_breakout_days" />
            </div>
        </div>

        <h3 class="mt-8 text-sm font-bold text-slate-900">出来高倍率（任意）</h3>
        <div class="mt-2 rounded-md border border-slate-200 p-4">
            <label class="flex items-center gap-2 text-sm font-medium text-slate-900">
                <input type="checkbox" name="buy_volume_enabled" value="1" @checked(old('buy_volume_enabled', $volume !== null)) class="h-4 w-4" data-group-toggle="buy-volume">
                使う
            </label>
            <div class="mt-3" data-group="buy-volume">
                <p class="text-xs text-slate-500">出来高倍率 ＝ 判断日の出来高 ÷ その前の M 営業日の平均出来高。最低倍率を空欄にすると、絞り込みはせず点数の元にだけ使えます。出来高倍率を計算できない銘柄は通過しません。</p>
                <div class="mt-2 flex flex-wrap items-center gap-2 text-sm">
                    <label for="buy_volume_period">その前の</label>
                    <input id="buy_volume_period" name="buy_volume_period" type="number" min="1" max="{{ \App\Models\SimulationCondition::MAX_WINDOW }}" step="1" value="{{ old('buy_volume_period', $volume['period'] ?? 20) }}" class="w-20 {{ $small }}">
                    <label for="buy_volume_min_ratio">営業日の平均と比べて</label>
                    <input id="buy_volume_min_ratio" name="buy_volume_min_ratio" type="text" inputmode="decimal" value="{{ old('buy_volume_min_ratio', $volume['min_ratio'] ?? '') }}" class="w-20 {{ $small }}">
                    倍以上
                </div>
                <x-field-error name="buy_volume_period" />
                <x-field-error name="buy_volume_min_ratio" />
            </div>
        </div>

        <h3 class="mt-8 text-sm font-bold text-slate-900">値動きの大きさ（任意）</h3>
        <div class="mt-2 rounded-md border border-slate-200 p-4">
            <label class="flex items-center gap-2 text-sm font-medium text-slate-900">
                <input type="checkbox" name="buy_volatility_enabled" value="1" @checked(old('buy_volatility_enabled', $volatility !== null)) class="h-4 w-4" data-group-toggle="buy-volatility">
                使う
            </label>
            <div class="mt-3" data-group="buy-volatility">
                <p class="text-xs text-slate-500">値動きの大きさ ＝ 判断日を含む直近 N 営業日の前日比（%）の標準偏差（標本）。下限以上・上限未満の銘柄が通過します（どちらか一方だけでもよい）。計算できない銘柄は通過しません。</p>
                <div class="mt-2 flex flex-wrap items-center gap-2 text-sm">
                    <label for="buy_volatility_period">直近</label>
                    <input id="buy_volatility_period" name="buy_volatility_period" type="number" min="2" max="{{ \App\Models\SimulationCondition::MAX_WINDOW }}" step="1" value="{{ old('buy_volatility_period', $volatility['period'] ?? 20) }}" class="w-20 {{ $small }}">
                    <label for="buy_volatility_min">営業日で</label>
                    <input id="buy_volatility_min" name="buy_volatility_min" type="text" inputmode="decimal" value="{{ old('buy_volatility_min', $volatility['min'] ?? '') }}" class="w-20 {{ $small }}" placeholder="下限">
                    <label for="buy_volatility_max">% 以上</label>
                    <input id="buy_volatility_max" name="buy_volatility_max" type="text" inputmode="decimal" value="{{ old('buy_volatility_max', $volatility['max'] ?? '') }}" class="w-20 {{ $small }}" placeholder="上限">
                    % 未満
                </div>
                <x-field-error name="buy_volatility_period" />
                <x-field-error name="buy_volatility_min" />
                <x-field-error name="buy_volatility_max" />
            </div>
        </div>

        </details>
    </section>

    {{-- 3. 並べ方 --}}
    <section class="rounded-lg border border-slate-200 bg-white p-6">
        <h2 class="text-lg font-bold text-slate-900">並べ方（買う順番）</h2>
        <p class="mt-1 text-sm text-slate-600">買い条件を通った候補を、選んだ値の高い順（または低い順）に並べて順位を付け、空き枠の数だけ上から買います。値を出せない銘柄は候補から外します。同じ値のときは銘柄コードの小さい順です。</p>
        <div class="mt-4 flex flex-wrap items-end gap-3 text-sm">
            <div>
                <label for="score_source" class="{{ $label }}">何で並べるか</label>
                <select id="score_source" name="score_source" class="mt-1 {{ $small }}" data-score-source>
                    @foreach (\App\Models\SimulationCondition::SCORE_SOURCES as $source => $sourceLabel)
                        <option value="{{ $source }}" @selected($scoreSource === $source)>{{ $sourceLabel }}</option>
                    @endforeach
                </select>
            </div>
            {{-- 期間は「MA 1 本」と「値動きの大きさ」のときだけ。選んでいない方の欄は無効にして送らない（conditions.js） --}}
            <div data-score-period-for="{{ \App\Domain\Backtest\BacktestCondition::SCORE_MA_SINGLE }}">
                <label for="score_period_ma" class="{{ $label }}">MA の期間</label>
                <select id="score_period_ma" name="score_period" class="mt-1 {{ $small }}">
                    @foreach (\App\Models\SimulationCondition::SCORE_MA_PERIODS as $p)
                        <option value="{{ $p }}" @selected($scorePeriod === $p)>MA{{ $p }}</option>
                    @endforeach
                </select>
            </div>
            <div data-score-period-for="{{ \App\Domain\Backtest\BacktestCondition::SCORE_VOLATILITY }}">
                <label for="score_period_volatility" class="{{ $label }}">日数</label>
                <select id="score_period_volatility" name="score_period" class="mt-1 {{ $small }}">
                    @foreach (\App\Models\SimulationCondition::SCORE_VOLATILITY_PERIODS as $p)
                        <option value="{{ $p }}" @selected($scorePeriod === $p)>{{ $p }} 日</option>
                    @endforeach
                </select>
            </div>
            <div data-score-period-for="{{ \App\Domain\Backtest\BacktestCondition::SCORE_TURNOVER }}">
                <label for="score_period_turnover" class="{{ $label }}">平均の日数</label>
                <select id="score_period_turnover" name="score_period" class="mt-1 {{ $small }}">
                    <option value="" @selected($scorePeriod === 0)>判断日 1 日</option>
                    @foreach (\App\Models\SimulationCondition::SCORE_TURNOVER_PERIODS as $p)
                        <option value="{{ $p }}" @selected($scorePeriod === $p)>{{ $p }} 営業日平均</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="score_order" class="{{ $label }}">向き</label>
                <select id="score_order" name="score_order" class="mt-1 {{ $small }}">
                    @foreach (\App\Models\SimulationCondition::SCORE_ORDERS as $order => $orderLabel)
                        <option value="{{ $order }}" @selected(($value('score_order') ?? 'desc') === $order)>{{ $orderLabel }}</option>
                    @endforeach
                </select>
            </div>
        </div>
        <ul class="mt-3 list-disc space-y-1 pl-5 text-xs text-slate-500">
            <li>MA 上昇率 × 評価係数の合計：上の MA ごとに「上昇率 × 評価係数」を出し、その合計で並べます（今までの点数）。</li>
            <li>MA の上昇率（1 本）：選んだ MA の上昇率で並べます。上の MA に入れていない期間でも選べます。</li>
            <li>出来高倍率：判断日の出来高 ÷ その前の 20 営業日の平均（「出来高倍率」の条件を使うときは、その期間）。</li>
            <li>前日比・値動きの大きさ：判断日の終値の前日比、直近 N 営業日の前日比の標準偏差。売買代金：判断日の売買代金（分割の調整をしない値）。N 営業日平均は、市場全体の営業日で数えた直近 N 日のうち値がある日の平均（N の 4 分の 3 以上の日数が要る）。</li>
        </ul>
        <x-field-error name="score_source" />
        <x-field-error name="score_period" />
        <x-field-error name="score_order" />
    </section>

    {{-- 4. 売り条件 --}}
    <section class="rounded-lg border border-slate-200 bg-white p-6">
        <h2 class="text-lg font-bold text-slate-900">売り条件</h2>
        <p class="mt-1 text-sm text-slate-600">グループ内はすべて満たしたとき（AND）、グループ同士はどれか 1 つ（OR）で売ります。売るときは常に全株です。A〜E は判断日の終値で判断して翌営業日に、F は日中に売ります。</p>
        <x-field-error name="sell_groups" />

        {{-- A：順位 --}}
        <div class="mt-5 rounded-md border border-slate-200 p-4">
            <label class="flex items-center gap-2 text-sm font-bold text-slate-900">
                <input type="checkbox" name="sell_rank_enabled" value="1" @checked($value('sell_rank_enabled')) class="h-4 w-4" data-group-toggle="sell-rank">
                A：順位
            </label>
            <div class="mt-3" data-group="sell-rank">
                <label for="sell_rank_n" class="{{ $label }}">保持する順位 N</label>
                <div class="mt-1 flex items-center gap-2 text-sm">
                    <input id="sell_rank_n" name="sell_rank_n" type="number" min="1" step="1" value="{{ $value('sell_rank_n') }}" class="w-32 {{ $small }}">
                    位より下、または圏外（スクリーニング不通過）になったら売る
                </div>
                <x-field-error name="sell_rank_n" />
            </div>
        </div>

        {{-- B：MA 変化率 --}}
        <div class="mt-4 rounded-md border border-slate-200 p-4">
            <label class="flex items-center gap-2 text-sm font-bold text-slate-900">
                <input type="checkbox" name="sell_ma_change_enabled" value="1" @checked($value('sell_ma_change_enabled')) class="h-4 w-4" data-group-toggle="sell-ma-change">
                B：MA 変化率
            </label>
            <div class="mt-3" data-group="sell-ma-change">
                <p class="text-xs text-slate-500">MA 変化率が売り基準以下（≤）になったら成立します。MA 期間は買い用 MA と別に指定できます。</p>
                <x-field-error name="sell_ma_changes" />
                <div data-rows="sell-ma-change" data-max="{{ \App\Models\SimulationCondition::MAX_ROWS }}" data-min="0" class="mt-2 space-y-2">
                    @foreach ($rows('sell_ma_changes') as $key => $row)
                        @include('conditions._sell_ma_change_row', ['key' => $key, 'row' => $row])
                    @endforeach
                </div>
                <button type="button" class="mt-2 {{ $addButton }}" data-add-row="sell-ma-change">＋ 条件を追加</button>
            </div>
        </div>

        {{-- C：MA 同士の上下関係 --}}
        <div class="mt-4 rounded-md border border-slate-200 p-4">
            <label class="flex items-center gap-2 text-sm font-bold text-slate-900">
                <input type="checkbox" name="sell_cross_enabled" value="1" @checked($value('sell_cross_enabled')) class="h-4 w-4" data-group-toggle="sell-cross">
                C：MA 同士の上下関係
            </label>
            <div class="mt-3" data-group="sell-cross">
                <p class="text-xs text-slate-500">MA(a) ＜ MA(b) になったら成立します（例：MA5 ＜ MA25）。MA 期間は買い用 MA と別に指定できます。</p>
                <x-field-error name="sell_crosses" />
                <div data-rows="sell-cross" data-max="{{ \App\Models\SimulationCondition::MAX_ROWS }}" data-min="0" class="mt-2 space-y-2">
                    @foreach ($rows('sell_crosses') as $key => $row)
                        @include('conditions._pair_row', ['prefix' => 'sell_crosses', 'key' => $key, 'row' => $row, 'operator' => '＜', 'periods' => null])
                    @endforeach
                </div>
                <button type="button" class="mt-2 {{ $addButton }}" data-add-row="sell-cross">＋ 条件を追加</button>
            </div>
        </div>

        {{-- D：トレーリングストップ --}}
        <div class="mt-4 rounded-md border border-slate-200 p-4">
            <label class="flex items-center gap-2 text-sm font-bold text-slate-900">
                <input type="checkbox" name="sell_trailing_enabled" value="1" @checked($value('sell_trailing_enabled')) class="h-4 w-4" data-group-toggle="sell-trailing">
                D：トレーリングストップ
            </label>
            <div class="mt-3" data-group="sell-trailing">
                <p class="text-xs text-slate-500">最高値は買値から出発し、買った後の終値で更新します。判断日の終値が「最高値 ×（1 − 下げ幅）」以下になったら成立し、翌営業日に売ります。</p>
                <div class="mt-2 flex items-center gap-2 text-sm">
                    <label for="sell_trailing_pct">最高値から</label>
                    <input id="sell_trailing_pct" name="sell_trailing_pct" type="text" inputmode="decimal" value="{{ $value('sell_trailing_pct') }}" class="w-24 {{ $small }}">
                    % 下がったら売る
                </div>
                <x-field-error name="sell_trailing_pct" />
            </div>
        </div>

        {{-- E：時間切れ --}}
        <div class="mt-4 rounded-md border border-slate-200 p-4">
            <label class="flex items-center gap-2 text-sm font-bold text-slate-900">
                <input type="checkbox" name="sell_time_enabled" value="1" @checked($value('sell_time_enabled')) class="h-4 w-4" data-group-toggle="sell-time">
                E：時間切れ
            </label>
            <div class="mt-3" data-group="sell-time">
                <p class="text-xs text-slate-500">買った日を 0 日目として、判断日が N 営業日目以降になったら成立し、翌営業日に売ります（市場の営業日で数えます）。</p>
                <div class="mt-2 flex items-center gap-2 text-sm">
                    <label for="sell_time_days">買ってから</label>
                    <input id="sell_time_days" name="sell_time_days" type="number" min="1" max="{{ \App\Models\SimulationCondition::MAX_TIME_DAYS }}" step="1" value="{{ $value('sell_time_days') }}" class="w-24 {{ $small }}">
                    営業日たったら売る
                </div>
                <x-field-error name="sell_time_days" />
            </div>
        </div>

        {{-- F：利確・損切り --}}
        <div class="mt-4 rounded-md border border-slate-200 p-4">
            <label class="flex items-center gap-2 text-sm font-bold text-slate-900">
                <input type="checkbox" name="sell_bracket_enabled" value="1" @checked($value('sell_bracket_enabled')) class="h-4 w-4" data-group-toggle="sell-bracket">
                F：利確・損切り（日中に売る）
            </label>
            <div class="mt-3" data-group="sell-bracket">
                <p class="text-xs text-slate-500">
                    線は実際の買値が基準です。その日の高値が利確の線に届けば利確、安値が損切りの線に届けば損切りとして、その日のうちに線の値段で売れたことにします。
                    寄付ですでに線を越えていたら寄付の値段です。同じ日に両方届いたら損切りが先とみなします。寄付で買った日は当日から、終値で買った場合は翌日から判定します。どちらか一方は空欄にできます。
                </p>
                <div class="mt-2 grid gap-3 sm:grid-cols-2">
                    <div>
                        <div class="flex items-center gap-2 text-sm">
                            <label for="sell_take_profit_pct">利確：買値から</label>
                            <input id="sell_take_profit_pct" name="sell_take_profit_pct" type="text" inputmode="decimal" value="{{ $value('sell_take_profit_pct') }}" class="w-24 {{ $small }}">
                            % 上
                        </div>
                        <x-field-error name="sell_take_profit_pct" />
                    </div>
                    <div>
                        <div class="flex items-center gap-2 text-sm">
                            <label for="sell_stop_loss_pct">損切り：買値から</label>
                            <input id="sell_stop_loss_pct" name="sell_stop_loss_pct" type="text" inputmode="decimal" value="{{ $value('sell_stop_loss_pct') }}" class="w-24 {{ $small }}">
                            % 下
                        </div>
                        <x-field-error name="sell_stop_loss_pct" />
                    </div>
                </div>
            </div>
        </div>
    </section>

    <div class="flex items-center gap-3">
        <button type="submit" class="rounded-md bg-slate-900 px-5 py-2.5 text-sm font-medium text-white hover:bg-slate-700">保存</button>
        <a href="{{ $cancelUrl }}" class="rounded-md px-4 py-2.5 text-sm text-slate-600 hover:bg-slate-100">キャンセル</a>
    </div>

    {{-- 行を追加するときの雛形。__KEY__ を JS が新しい番号に置き換える --}}
    <template data-template="buy-ma">
        @include('conditions._buy_ma_row', ['key' => '__KEY__', 'row' => ['period' => '', 'min_rate' => '0', 'weight' => '1']])
    </template>
    <template data-template="buy-relation">
        @include('conditions._pair_row', ['prefix' => 'buy_relations', 'key' => '__KEY__', 'row' => [], 'operator' => '＞', 'periods' => $buyPeriods])
    </template>
    <template data-template="buy-cross">
        @include('conditions._cross_row', ['key' => '__KEY__', 'row' => [], 'periods' => $buyPeriods])
    </template>
    <template data-template="sell-ma-change">
        @include('conditions._sell_ma_change_row', ['key' => '__KEY__', 'row' => ['period' => '', 'threshold' => '0']])
    </template>
    <template data-template="sell-cross">
        @include('conditions._pair_row', ['prefix' => 'sell_crosses', 'key' => '__KEY__', 'row' => [], 'operator' => '＜', 'periods' => null])
    </template>
</form>

@push('scripts')
    @vite('resources/js/conditions.js')
@endpush

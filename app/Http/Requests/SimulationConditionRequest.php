<?php

namespace App\Http\Requests;

use App\Domain\Backtest\BacktestCondition;
use App\Domain\Backtest\Budget;
use App\Models\SimulationCondition;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * 売買ルールの入力チェック（docs/02 §5）。
 * 1 項目で決まるものは rules()、複数項目の組み合わせで決まるものは after() で判定する。
 */
class SimulationConditionRequest extends FormRequest
{
    /** 上昇率・係数・売り基準の書式。bcmath でそのまま計算できる 10 進数だけを受け付ける */
    private const DECIMAL_PATTERN = '/^-?\d{1,6}(\.\d{1,6})?$/';

    private const MAX_PERIOD = 500;

    /** 売り D・F の割合（%）の書式。0 以上の 10 進数（範囲は after() で確かめる） */
    private const PERCENT_PATTERN = '/^\d{1,4}(\.\d{1,6})?$/';

    /** 入力の前処理：チェックボックスを true/false に、行が無い項目を空配列にそろえる */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'sell_rank_enabled' => $this->boolean('sell_rank_enabled'),
            'sell_ma_change_enabled' => $this->boolean('sell_ma_change_enabled'),
            'sell_cross_enabled' => $this->boolean('sell_cross_enabled'),
            'buy_breakout_enabled' => $this->boolean('buy_breakout_enabled'),
            'buy_volume_enabled' => $this->boolean('buy_volume_enabled'),
            'buy_volatility_enabled' => $this->boolean('buy_volatility_enabled'),
            'score_source' => $this->input('score_source', BacktestCondition::SCORE_MA_RATE),
            'score_order' => $this->input('score_order', BacktestCondition::ORDER_DESC),
            'decision_frequency' => $this->input('decision_frequency', BacktestCondition::DECISION_DAILY),
            'price_filter' => $this->input('price_filter', BacktestCondition::PRICE_AFTER_ADJUSTED),
            'cut_factors' => $this->input('cut_factors', []),
            'sell_trailing_enabled' => $this->boolean('sell_trailing_enabled'),
            'sell_time_enabled' => $this->boolean('sell_time_enabled'),
            'sell_bracket_enabled' => $this->boolean('sell_bracket_enabled'),
            'fill_cash' => $this->boolean('fill_cash'),
            'hold_over_max' => $this->boolean('hold_over_max'),
            'buy_mas' => $this->input('buy_mas', []),
            'buy_relations' => $this->input('buy_relations', []),
            'buy_crosses' => $this->input('buy_crosses', []),
            'sell_ma_changes' => $this->input('sell_ma_changes', []),
            'sell_crosses' => $this->input('sell_crosses', []),
        ]);
    }

    public function rules(): array
    {
        $decimal = ['required', 'regex:'.self::DECIMAL_PATTERN];
        $period = ['required', 'integer', 'min:2', 'max:'.self::MAX_PERIOD];
        $max = SimulationCondition::MAX_ROWS;

        return [
            'name' => ['required', 'string', 'max:100', Rule::unique('simulation_conditions', 'name')->ignore($this->route('condition'))],
            'capital' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'target_holdings' => ['required', 'integer', 'min:1', 'max:1000'],
            'buy_timing' => ['required', Rule::in(array_keys(SimulationCondition::TIMINGS))],
            'sell_timing' => ['required', Rule::in(array_keys(SimulationCondition::TIMINGS))],
            'memo' => ['nullable', 'string', 'max:2000'],

            // MA で並べない条件（売買代金の高い順など）は、買いの MA を 0 本にできる（2026-11-19、第4弾）
            'buy_mas' => ['present', 'array', $this->input('score_source') === BacktestCondition::SCORE_MA_RATE ? 'min:1' : 'min:0', "max:{$max}"],
            // 買い MA だけ MA1（終値そのもの）を許す。上昇率は前日比になる（2026-11-06）
            'buy_mas.*.period' => ['required', 'integer', 'min:1', 'max:'.self::MAX_PERIOD, 'distinct'],
            // 下限（最低上昇率）は空欄にできる（下限なし。2026-11-11）
            'buy_mas.*.min_rate' => ['nullable', 'regex:'.self::DECIMAL_PATTERN],
            // 上昇率の上限（任意。2026-11-08）。下限 ≦ 上昇率 ＜ 上限
            'buy_mas.*.max_rate' => ['nullable', 'regex:'.self::DECIMAL_PATTERN],
            'buy_mas.*.weight' => $decimal,
            'buy_relations' => ['array', 'max:'.SimulationCondition::MAX_BUY_PAIRS],
            'buy_relations.*.a' => ['required'],
            'buy_relations.*.b' => ['required'],
            'buy_crosses' => ['array', 'max:'.SimulationCondition::MAX_BUY_PAIRS],
            'buy_crosses.*.x' => ['required'],
            'buy_crosses.*.y' => ['required'],
            'buy_crosses.*.days' => ['required', 'integer', 'min:1', 'max:'.SimulationCondition::MAX_CROSS_DAYS],
            'buy_breakout_enabled' => ['boolean'],
            'buy_breakout_period' => ['exclude_unless:buy_breakout_enabled,true', 'required', 'integer', 'min:2', 'max:'.SimulationCondition::MAX_WINDOW],
            'buy_breakout_days' => ['exclude_unless:buy_breakout_enabled,true', 'required', 'integer', 'min:1', 'max:'.SimulationCondition::MAX_CROSS_DAYS],
            'buy_volume_enabled' => ['boolean'],
            'buy_volume_period' => ['exclude_unless:buy_volume_enabled,true', 'required', 'integer', 'min:1', 'max:'.SimulationCondition::MAX_WINDOW],
            'buy_volume_min_ratio' => ['exclude_unless:buy_volume_enabled,true', 'nullable', 'regex:'.self::PERCENT_PATTERN],
            // 値動きの大きさ（2026-11-08）：直近 N 日の前日比の標準偏差の下限・上限（%）
            'buy_volatility_enabled' => ['boolean'],
            'buy_volatility_period' => ['exclude_unless:buy_volatility_enabled,true', 'required', 'integer', 'min:2', 'max:'.SimulationCondition::MAX_WINDOW],
            'buy_volatility_min' => ['exclude_unless:buy_volatility_enabled,true', 'nullable', 'regex:'.self::PERCENT_PATTERN],
            'buy_volatility_max' => ['exclude_unless:buy_volatility_enabled,true', 'nullable', 'regex:'.self::PERCENT_PATTERN],
            'score_source' => ['required', Rule::in(array_keys(SimulationCondition::SCORE_SOURCES))],
            // 並べ方の期間（MA 1 本なら MA の期間、値動きなら日数）と向き（2026-11-11、docs/02 §3.4）
            // 売買代金は、空（判断日 1 日）か 20・60 営業日平均（2026-11-19）
            'score_period' => $this->input('score_source') === BacktestCondition::SCORE_TURNOVER
                ? ['nullable', 'integer', Rule::in(SimulationCondition::SCORE_TURNOVER_PERIODS)]
                : ['exclude_unless:score_source,'.BacktestCondition::SCORE_MA_SINGLE.','.BacktestCondition::SCORE_VOLATILITY, 'required', 'integer'],
            // 判断の日・下位を外す・株価の範囲の当て方（2026-11-19、第4弾）
            'decision_frequency' => ['required', Rule::in(array_keys(SimulationCondition::DECISION_FREQUENCIES))],
            'cut_factors' => ['nullable', 'array'],
            'cut_factors.*' => [Rule::in(BacktestCondition::CUT_FACTORS), 'distinct'],
            'cut_pct' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'price_filter' => ['required', Rule::in(array_keys(SimulationCondition::PRICE_FILTERS))],
            'fill_cash' => ['boolean'],
            // 持ち株は上限を超えても持つ：株価の範囲を先に調整前で当てるときだけ（今までの当て方では、持ち株はもともと株価で売られない）
            'hold_over_max' => ['boolean'],
            'score_order' => ['required', Rule::in(array_keys(SimulationCondition::SCORE_ORDERS))],
            'price_max' => ['required', 'integer', 'min:1'],
            'price_min' => ['nullable', 'integer', 'min:0'],

            'sell_rank_enabled' => ['boolean'],
            'sell_rank_n' => ['exclude_unless:sell_rank_enabled,true', 'required', 'integer', 'min:1'],
            'sell_ma_change_enabled' => ['boolean'],
            'sell_ma_changes' => ['exclude_unless:sell_ma_change_enabled,true', 'array', 'min:1', "max:{$max}"],
            'sell_ma_changes.*.period' => ['exclude_unless:sell_ma_change_enabled,true', ...$period],
            'sell_ma_changes.*.threshold' => ['exclude_unless:sell_ma_change_enabled,true', ...$decimal],
            'sell_cross_enabled' => ['boolean'],
            'sell_crosses' => ['exclude_unless:sell_cross_enabled,true', 'array', 'min:1', "max:{$max}"],
            'sell_crosses.*.a' => ['exclude_unless:sell_cross_enabled,true', ...$period],
            'sell_crosses.*.b' => ['exclude_unless:sell_cross_enabled,true', ...$period],
            'sell_trailing_enabled' => ['boolean'],
            'sell_trailing_pct' => ['exclude_unless:sell_trailing_enabled,true', 'required', 'regex:'.self::PERCENT_PATTERN],
            'sell_time_enabled' => ['boolean'],
            'sell_time_days' => ['exclude_unless:sell_time_enabled,true', 'required', 'integer', 'min:1', 'max:'.SimulationCondition::MAX_TIME_DAYS],
            'sell_bracket_enabled' => ['boolean'],
            'sell_take_profit_pct' => ['exclude_unless:sell_bracket_enabled,true', 'nullable', 'regex:'.self::PERCENT_PATTERN],
            'sell_stop_loss_pct' => ['exclude_unless:sell_bracket_enabled,true', 'nullable', 'regex:'.self::PERCENT_PATTERN],
        ];
    }

    /** 複数の項目を組み合わせたチェック */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                // 1 項目のチェックで既にエラーがある値は使わない（エラーが二重に出るのを避ける）
                $errors = $validator->errors();

                // 持ち株は上限を超えても持つ：株価の範囲を先に調整前で当てるときだけ（今までの当て方では、持ち株はもともと株価で売られない。2026-11-28）
                if ($this->boolean('hold_over_max') && $this->input('price_filter') !== BacktestCondition::PRICE_BEFORE_RAW) {
                    $validator->errors()->add('hold_over_max', '「持っている株は上限を超えても持ち続ける」は、株価の範囲の当て方が「並べる前に、調整前の終値で」のときだけ選べます');
                }

                if (! $errors->hasAny(['capital', 'target_holdings', 'price_max'])) {
                    $limit = Budget::maxPrice((int) $this->input('capital'), (int) $this->input('target_holdings'));
                    if ($limit < 1) {
                        $validator->errors()->add('capital', '1 銘柄あたりの予算が 100 円未満です。運用金額を増やすか、目標保有銘柄数を減らしてください');
                    } elseif ((int) $this->input('price_max') > $limit) {
                        $validator->errors()->add('price_max', '株価上限は 1 銘柄あたりの予算 ÷ 100（'.number_format($limit).' 円）以下にしてください');
                    }
                }

                if (! $errors->hasAny(['price_max', 'price_min']) && $this->filled('price_min')
                    && (int) $this->input('price_min') > (int) $this->input('price_max')) {
                    $validator->errors()->add('price_min', '株価下限は株価上限以下にしてください');
                }

                foreach ($this->input('buy_mas') as $key => $ma) {
                    $min = $ma['min_rate'] ?? null;
                    $max = $ma['max_rate'] ?? null;
                    if (($max ?? '') !== '' && ($min ?? '') !== '' && ! $errors->hasAny(["buy_mas.{$key}.min_rate", "buy_mas.{$key}.max_rate"]) && bccomp((string) $max, (string) $min, 6) <= 0) {
                        $validator->errors()->add("buy_mas.{$key}.max_rate", '上限は最低上昇率より大きくしてください（使わないときは空欄）');
                    }
                }

                if ($this->boolean('buy_volatility_enabled') && ! $errors->hasAny(['buy_volatility_min', 'buy_volatility_max'])) {
                    if (! $this->filled('buy_volatility_min') && ! $this->filled('buy_volatility_max')) {
                        $validator->errors()->add('buy_volatility_min', '値動きの大きさを使うときは、下限と上限の少なくとも一方を入力してください');
                    } elseif ($this->filled('buy_volatility_min') && $this->filled('buy_volatility_max')
                        && bccomp((string) $this->input('buy_volatility_max'), (string) $this->input('buy_volatility_min'), 6) <= 0) {
                        $validator->errors()->add('buy_volatility_max', '上限は下限より大きくしてください');
                    }
                }

                $periods = array_map('intval', array_column($this->input('buy_mas'), 'period'));
                foreach ($this->input('buy_relations') as $key => $relation) {
                    $this->checkBuyLines($validator, "buy_relations.{$key}", 'a', 'b', $relation, $periods);
                }
                foreach ($this->input('buy_crosses') as $key => $cross) {
                    $this->checkBuyLines($validator, "buy_crosses.{$key}", 'x', 'y', $cross, $periods);
                }

                if ($this->boolean('sell_cross_enabled')) {
                    foreach ($this->input('sell_crosses') as $key => $cross) {
                        $this->checkPair($validator, "sell_crosses.{$key}", $cross);
                    }
                }

                // 並べ方の期間は、選べる値（事前計算の値と同じ期間・日数）だけにする。出来高倍率は条件を使わなければ 20 日で計算する
                if (! $errors->has('score_period')) {
                    $choices = match ($this->input('score_source')) {
                        BacktestCondition::SCORE_MA_SINGLE => SimulationCondition::SCORE_MA_PERIODS,
                        BacktestCondition::SCORE_VOLATILITY => SimulationCondition::SCORE_VOLATILITY_PERIODS,
                        default => null,
                    };
                    if ($choices !== null && ! in_array((int) $this->input('score_period'), $choices, true)) {
                        $validator->errors()->add('score_period', '並べ方の期間は '.implode('・', $choices).' から選んでください');
                    }
                }
                if ($this->boolean('buy_volume_enabled') && $this->filled('buy_volume_min_ratio') && ! $validator->errors()->has('buy_volume_min_ratio')
                    && bccomp((string) $this->input('buy_volume_min_ratio'), '0', 6) <= 0) {
                    $validator->errors()->add('buy_volume_min_ratio', '最低倍率は 0 より大きくしてください（使わないときは空欄）');
                }

                $this->checkPercent($validator, 'sell_trailing_enabled', 'sell_trailing_pct', '100', '下げ幅は 0 より大きく 100 未満にしてください', false);
                $this->checkPercent($validator, 'sell_bracket_enabled', 'sell_take_profit_pct', '1000', '利確は 0 より大きく 1000 以下にしてください', true);
                $this->checkPercent($validator, 'sell_bracket_enabled', 'sell_stop_loss_pct', '100', '損切りは 0 より大きく 100 未満にしてください', false);
                if ($this->boolean('sell_bracket_enabled') && ! $this->filled('sell_take_profit_pct') && ! $this->filled('sell_stop_loss_pct')) {
                    $validator->errors()->add('sell_take_profit_pct', '売り条件 F を使うときは、利確と損切りの少なくとも一方を入力してください');
                }

                $groups = ['sell_rank_enabled', 'sell_ma_change_enabled', 'sell_cross_enabled', 'sell_trailing_enabled', 'sell_time_enabled', 'sell_bracket_enabled'];
                if (! array_filter($groups, fn ($group) => $this->boolean($group))) {
                    $validator->errors()->add('sell_groups', '売り条件は A〜F のうち少なくとも 1 つを使用してください');
                }
            },
        ];
    }

    /**
     * 売り D・F の割合の範囲チェック：0 より大きく、上限未満（$inclusive なら上限以下）
     */
    private function checkPercent(Validator $validator, string $enabled, string $key, string $max, string $message, bool $inclusive): void
    {
        if (! $this->boolean($enabled) || ! $this->filled($key) || $validator->errors()->has($key)) {
            return;
        }

        $value = (string) $this->input($key);
        $overMax = $inclusive ? bccomp($value, $max, 6) > 0 : bccomp($value, $max, 6) >= 0;
        if (bccomp($value, '0', 6) <= 0 || $overMax) {
            $validator->errors()->add($key, $message);
        }
    }

    /**
     * 売り C：MA(a) と MA(b) の組み合わせのチェック（期間は買い用 MA とは独立に入力する）
     */
    private function checkPair(Validator $validator, string $key, mixed $pair): void
    {
        $a = $pair['a'] ?? null;
        $b = $pair['b'] ?? null;
        if ($validator->errors()->hasAny(["{$key}.a", "{$key}.b"]) || ! is_numeric($a) || ! is_numeric($b)) {
            return;
        }

        if ((int) $a === (int) $b) {
            $validator->errors()->add("{$key}.a", '左右には別の MA を指定してください');
        }
    }

    /**
     * 買いの上下関係・抜け条件の左右のチェック。
     * 左右はそれぞれ「株価」か、上の買い MA に登録した期間から選ばれていて、別のものであること
     *
     * @param  list<int>  $allowed  買い MA の期間
     */
    private function checkBuyLines(Validator $validator, string $key, string $first, string $second, mixed $row, array $allowed): void
    {
        $left = $row[$first] ?? null;
        $right = $row[$second] ?? null;
        if ($validator->errors()->hasAny(["{$key}.{$first}", "{$key}.{$second}"])) {
            return;
        }

        $valid = fn ($line) => $line === BacktestCondition::PRICE
            || (is_numeric($line) && in_array((int) $line, $allowed, true));
        if (! $valid($left) || ! $valid($right)) {
            $validator->errors()->add("{$key}.{$first}", '株価か、上の買い MA に登録した期間を選んでください');
        } elseif ((string) $left === (string) $right) {
            $validator->errors()->add("{$key}.{$first}", '左右には別のものを指定してください');
        }
    }

    public function attributes(): array
    {
        return [
            'name' => '売買ルール名',
            'capital' => '運用金額',
            'target_holdings' => '目標保有銘柄数',
            'buy_timing' => '買い約定タイミング',
            'sell_timing' => '売り約定タイミング',
            'memo' => 'メモ',
            'buy_mas' => '買い MA',
            'buy_mas.*.period' => 'MA 期間',
            'buy_mas.*.min_rate' => '最低上昇率',
            'buy_mas.*.max_rate' => '上限',
            'buy_volatility_period' => '日数',
            'buy_volatility_min' => '下限',
            'buy_volatility_max' => '上限',
            'buy_mas.*.weight' => '評価係数',
            'buy_relations' => 'MA の上下関係',
            'buy_relations.*.a' => '上下関係の左',
            'buy_relations.*.b' => '上下関係の右',
            'buy_crosses' => '上に抜けてから○日以内',
            'buy_crosses.*.x' => '抜ける側',
            'buy_crosses.*.y' => '抜かれる側',
            'buy_crosses.*.days' => '日数',
            'price_max' => '株価上限',
            'price_min' => '株価下限',
            'sell_rank_n' => '保持する順位',
            'sell_ma_changes' => '売り条件 B',
            'sell_ma_changes.*.period' => 'MA 期間',
            'sell_ma_changes.*.threshold' => '売り基準',
            'sell_crosses' => '売り条件 C',
            'sell_crosses.*.a' => 'MA(a) の期間',
            'sell_crosses.*.b' => 'MA(b) の期間',
            'buy_breakout_period' => '期間',
            'buy_breakout_days' => '日数',
            'buy_volume_period' => '期間',
            'buy_volume_min_ratio' => '最低倍率',
            'score_source' => '並べ方',
            'score_period' => '並べ方の期間',
            'score_order' => '並べ方の向き',
            'decision_frequency' => '判断の日',
            'cut_factors' => '外す物差し',
            'cut_pct' => '外す割合',
            'price_filter' => '株価の範囲の当て方',
            'fill_cash' => '余ったお金で株数を足す',
            'hold_over_max' => '持っている株は上限を超えても持ち続ける',
            'sell_trailing_pct' => '下げ幅',
            'sell_time_days' => '日数',
            'sell_take_profit_pct' => '利確',
            'sell_stop_loss_pct' => '損切り',
        ];
    }

    public function messages(): array
    {
        $decimalMessage = ':attribute は小数で入力してください（例：0.5、0、-0.2。小数点以下 6 桁まで）';

        return [
            'buy_mas.*.min_rate.regex' => $decimalMessage,
            'buy_mas.*.max_rate.regex' => $decimalMessage,
            'buy_volatility_min.regex' => ':attribute は 0 以上の数で入力してください（例：1.29）',
            'buy_volatility_max.regex' => ':attribute は 0 以上の数で入力してください（例：2.22）',
            'buy_mas.*.weight.regex' => $decimalMessage,
            'sell_ma_changes.*.threshold.regex' => $decimalMessage,
            'buy_volume_min_ratio.regex' => ':attribute は 0 より大きい数で入力してください（例：2、1.5）',
            'sell_trailing_pct.regex' => ':attribute は 0 より大きい数で入力してください（例：10、2.5）',
            'sell_take_profit_pct.regex' => ':attribute は 0 より大きい数で入力してください（例：10、2.5）',
            'sell_stop_loss_pct.regex' => ':attribute は 0 より大きい数で入力してください（例：10、2.5）',
            'buy_mas.*.period.distinct' => '同じ期間の MA が重複しています',
            'buy_mas.required' => '買い MA を 1 本以上登録してください',
            'buy_mas.min' => '買い MA を 1 本以上登録してください',
            'sell_ma_changes.min' => '売り条件 B を使うときは、条件を 1 件以上登録してください',
            'sell_crosses.min' => '売り条件 C を使うときは、条件を 1 件以上登録してください',
        ];
    }

    /**
     * 保存する値。行の番号を詰め直し、数値の型をそろえる。OFF の売りグループの値は捨てる
     *
     * @return array<string, mixed>
     */
    public function toAttributes(): array
    {
        $data = $this->validated();
        $rows = fn (string $key, callable $map) => array_values(array_map($map, $data[$key] ?? []));
        $pair = fn ($r) => ['a' => (int) $r['a'], 'b' => (int) $r['b']];
        // 買いの左右：株価は 'price' のまま、MA は期間を数字にする
        $line = fn ($v) => $v === BacktestCondition::PRICE ? BacktestCondition::PRICE : (int) $v;

        return [
            'name' => $data['name'],
            'capital' => (int) $data['capital'],
            'target_holdings' => (int) $data['target_holdings'],
            'buy_timing' => $data['buy_timing'],
            'sell_timing' => $data['sell_timing'],
            // 画面の表示順にそろえる
            'memo' => $data['memo'] ?? null,
            // 上限（max_rate）は入れたときだけ持たせる（空欄なら今までと同じ形で保存する）
            // 下限が空欄なら null（下限なし）
            'buy_mas' => $rows('buy_mas', fn ($r) => ['period' => (int) $r['period'], 'min_rate' => ($r['min_rate'] ?? '') === '' ? null : $r['min_rate']]
                + (($r['max_rate'] ?? '') === '' ? [] : ['max_rate' => $r['max_rate']]) + ['weight' => $r['weight']]),
            'buy_relations' => $rows('buy_relations', fn ($r) => ['a' => $line($r['a']), 'b' => $line($r['b'])]),
            'buy_crosses' => $rows('buy_crosses', fn ($r) => ['x' => $line($r['x']), 'y' => $line($r['y']), 'days' => (int) $r['days']]),
            'buy_breakout' => $data['buy_breakout_enabled']
                ? ['period' => (int) $data['buy_breakout_period'], 'days' => (int) $data['buy_breakout_days']]
                : null,
            'buy_volume' => $data['buy_volume_enabled']
                ? ['period' => (int) $data['buy_volume_period'], 'min_ratio' => $data['buy_volume_min_ratio'] ?? null]
                : null,
            'buy_volatility' => $data['buy_volatility_enabled']
                ? ['period' => (int) $data['buy_volatility_period'], 'min' => $data['buy_volatility_min'] ?? null, 'max' => $data['buy_volatility_max'] ?? null]
                : null,
            'score_source' => $data['score_source'],
            'score_period' => isset($data['score_period']) ? (int) $data['score_period'] : null,
            'score_order' => $data['score_order'],
            'decision_frequency' => $data['decision_frequency'],
            // 物差しと割合がそろったときだけ持たせる（どちらか欠けたら外さない）
            'cut_factors' => ($data['cut_factors'] ?? []) !== [] && ($data['cut_pct'] ?? null) !== null ? array_values($data['cut_factors']) : [],
            'cut_pct' => ($data['cut_factors'] ?? []) !== [] && ($data['cut_pct'] ?? null) !== null ? $data['cut_pct'] : null,
            'price_filter' => $data['price_filter'],
            'fill_cash' => $data['fill_cash'],
            'hold_over_max' => $data['hold_over_max'],
            'price_max' => (int) $data['price_max'],
            'price_min' => isset($data['price_min']) ? (int) $data['price_min'] : null,
            'sell_rank_enabled' => $data['sell_rank_enabled'],
            'sell_rank_n' => $data['sell_rank_enabled'] ? (int) $data['sell_rank_n'] : null,
            'sell_ma_change_enabled' => $data['sell_ma_change_enabled'],
            'sell_ma_changes' => $data['sell_ma_change_enabled']
                ? $rows('sell_ma_changes', fn ($r) => ['period' => (int) $r['period'], 'threshold' => $r['threshold']])
                : [],
            'sell_cross_enabled' => $data['sell_cross_enabled'],
            'sell_crosses' => $data['sell_cross_enabled'] ? $rows('sell_crosses', $pair) : [],
            'sell_trailing_enabled' => $data['sell_trailing_enabled'],
            'sell_trailing_pct' => $data['sell_trailing_enabled'] ? $data['sell_trailing_pct'] : null,
            'sell_time_enabled' => $data['sell_time_enabled'],
            'sell_time_days' => $data['sell_time_enabled'] ? (int) $data['sell_time_days'] : null,
            'sell_bracket_enabled' => $data['sell_bracket_enabled'],
            'sell_take_profit_pct' => $data['sell_bracket_enabled'] ? ($data['sell_take_profit_pct'] ?? null) : null,
            'sell_stop_loss_pct' => $data['sell_bracket_enabled'] ? ($data['sell_stop_loss_pct'] ?? null) : null,
        ];
    }
}

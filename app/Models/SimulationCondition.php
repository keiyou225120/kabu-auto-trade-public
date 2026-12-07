<?php

namespace App\Models;

use App\Domain\Backtest\BacktestCondition;
use App\Domain\Backtest\Budget;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 売買ルール（docs/02）
 */
class SimulationCondition extends Model
{
    use HasFactory;

    /**
     * 対象市場（市場コード => 表示名）。並び順は画面の表示順。
     * プライム・スタンダード・グロースは普通株だけ、「その他」は ETF・REIT など市場コード 0109 の銘柄すべてを対象にする（Stock::scopeUniverse）
     */
    public const MARKETS = [
        '0111' => 'プライム',
        '0112' => 'スタンダード',
        '0113' => 'グロース',
        self::OTHER_MARKET => 'その他（ETF など）',
    ];

    /** ETF・REIT・ETN などがまとめて入る市場コード（J-Quants の「その他」。2026-11-06 に対象市場へ追加） */
    public const OTHER_MARKET = '0109';

    /** 対象市場の初期値（今までどおり普通株の 3 市場）。バックテスト実行画面と backtest:run-all の既定 */
    public const DEFAULT_MARKETS = ['0111', '0112', '0113'];

    public const TIMING_OPEN = 'open';

    public const TIMING_CLOSE = 'close';

    public const TIMINGS = [
        self::TIMING_OPEN => '翌営業日の始値（寄付成行）',
        self::TIMING_CLOSE => '翌営業日の終値（引け成行）',
    ];

    /** 買い MA・売り B・売り C の行数の上限 */
    public const MAX_ROWS = 5;

    /** 買いの上下関係・抜け条件の件数の上限 */
    public const MAX_BUY_PAIRS = 10;

    /** 「上に抜けてから○日以内」の○日の上限（暫定） */
    public const MAX_CROSS_DAYS = 60;

    /** 並べ方の元（点数の元。値 => 表示名。docs/02 §3.4） */
    public const SCORE_SOURCES = [
        BacktestCondition::SCORE_MA_RATE => 'MA 上昇率 × 評価係数の合計',
        BacktestCondition::SCORE_MA_SINGLE => 'MA の上昇率（1 本）',
        BacktestCondition::SCORE_VOLUME_RATIO => '出来高倍率',
        BacktestCondition::SCORE_CHANGE_RATE => '前日比',
        BacktestCondition::SCORE_VOLATILITY => '値動きの大きさ',
        BacktestCondition::SCORE_TURNOVER => '売買代金',
    ];

    /** 並べ方の向き（値 => 表示名） */
    public const SCORE_ORDERS = [
        BacktestCondition::ORDER_DESC => '高い順',
        BacktestCondition::ORDER_ASC => '低い順',
    ];

    /** 並べ方「MA の上昇率（1 本）」で選べる期間（事前計算の値と同じ 5〜100） */
    public const SCORE_MA_PERIODS = [5, 10, 15, 20, 25, 30, 35, 40, 45, 50, 55, 60, 65, 70, 75, 80, 85, 90, 95, 100];

    /** 並べ方「値動きの大きさ」で選べる日数（事前計算の値と同じ 20・60） */
    public const SCORE_VOLATILITY_PERIODS = [20, 60];

    /** 並べ方「売買代金」で選べる平均の日数（空＝判断日 1 日。2026-11-19） */
    public const SCORE_TURNOVER_PERIODS = [20, 60];

    /** 判断の日（値 => 表示名。2026-11-19、第4弾。週末だけは 2026-11-24） */
    public const DECISION_FREQUENCIES = [
        BacktestCondition::DECISION_DAILY => '毎日',
        BacktestCondition::DECISION_WEEK_END => '週末だけ（その週の最後の営業日）',
        BacktestCondition::DECISION_MONTH_END => '月末だけ（その月の最後の営業日）',
    ];

    /** 下位を外す物差し（値 => 表示名。市場全体の営業日で数える） */
    public const CUT_FACTORS = [
        BacktestCondition::CUT_HIGH52 => '52 週高値への近さ',
        BacktestCondition::CUT_MOM12_1 => '12-1 モメンタム',
        BacktestCondition::CUT_RET1M => '1 か月の上がり方',
        BacktestCondition::CUT_VOL60 => '値動きの大きさ 60 日（上から外す）',
    ];

    /** 株価の範囲の当て方（値 => 表示名） */
    public const PRICE_FILTERS = [
        BacktestCondition::PRICE_AFTER_ADJUSTED => '並べた後に、調整後の終値で（今まで）',
        BacktestCondition::PRICE_BEFORE_RAW => '並べる前に、調整前の終値で',
    ];

    /** 高値更新の期間 N・出来高倍率の期間 M の上限（暫定） */
    public const MAX_WINDOW = 250;

    /** 売り E（時間切れ）の日数の上限（暫定） */
    public const MAX_TIME_DAYS = 250;

    /** 売りグループ（画面・一覧の表示名） */
    public const SELL_GROUPS = [
        'A' => '順位',
        'B' => 'MA 変化率',
        'C' => 'MA 同士の上下関係',
        'D' => 'トレーリングストップ',
        'E' => '時間切れ',
        'F' => '利確・損切り',
    ];

    protected $guarded = [];

    /**
     * target_markets 列は使わない（2026-11-08 から、対象は実行するときに選ぶ：docs/03 §13）。
     * 列は NOT NULL で、過去の条件の値も残しておくので、新しい条件には 3 市場を入れておく
     */
    protected $attributes = ['target_markets' => '["0111","0112","0113"]'];

    protected function casts(): array
    {
        return [
            'capital' => 'integer',
            'target_holdings' => 'integer',
            'price_max' => 'integer',
            'price_min' => 'integer',
            'target_markets' => 'array',
            'buy_mas' => 'array',
            'buy_relations' => 'array',
            'buy_crosses' => 'array',
            'buy_breakout' => 'array',
            'buy_volume' => 'array',
            'buy_volatility' => 'array',
            'score_period' => 'integer',
            'cut_factors' => 'array',
            'sell_rank_enabled' => 'boolean',
            'sell_rank_n' => 'integer',
            'sell_ma_change_enabled' => 'boolean',
            'sell_ma_changes' => 'array',
            'sell_cross_enabled' => 'boolean',
            'sell_crosses' => 'array',
            'sell_trailing_enabled' => 'boolean',
            'sell_time_enabled' => 'boolean',
            'sell_time_days' => 'integer',
            'sell_bracket_enabled' => 'boolean',
            'fill_cash' => 'boolean',
            'hold_over_max' => 'boolean',
        ];
    }

    /** 新規登録画面の初期値（docs/02 §3.1 の例：5・25・75 日、最低上昇率 0、係数 1） */
    public static function defaults(): self
    {
        $capital = 1_000_000;
        $holdings = 5;

        return new self([
            'capital' => $capital,
            'target_holdings' => $holdings,
            'buy_timing' => self::TIMING_OPEN,
            'sell_timing' => self::TIMING_OPEN,
            'buy_mas' => [
                ['period' => 5, 'min_rate' => '0', 'weight' => '1'],
                ['period' => 25, 'min_rate' => '0', 'weight' => '1'],
                ['period' => 75, 'min_rate' => '0', 'weight' => '1'],
            ],
            'buy_relations' => [],
            'buy_crosses' => [],
            'buy_breakout' => null,
            'buy_volume' => null,
            'buy_volatility' => null,
            'score_source' => BacktestCondition::SCORE_MA_RATE,
            'score_period' => null,
            'score_order' => BacktestCondition::ORDER_DESC,
            'decision_frequency' => BacktestCondition::DECISION_DAILY,
            'cut_factors' => [],
            'cut_pct' => null,
            'price_filter' => BacktestCondition::PRICE_AFTER_ADJUSTED,
            'fill_cash' => false,
            'hold_over_max' => false,
            'price_max' => Budget::maxPrice($capital, $holdings),
            'sell_rank_enabled' => true,
            'sell_rank_n' => 10,
            'sell_ma_change_enabled' => false,
            'sell_ma_changes' => [],
            'sell_cross_enabled' => false,
            'sell_crosses' => [],
            'sell_trailing_enabled' => false,
            'sell_time_enabled' => false,
            'sell_bracket_enabled' => false,
        ]);
    }

    /**
     * 複製用の、保存していない条件。中身は同じで、名前だけ「元の名前（コピー）」にする。
     * その名前がすでにあれば「（コピー 2）」「（コピー 3）」…と番号を付ける
     */
    public function replicateForCopy(): self
    {
        $copy = $this->replicate();

        // 売買ルール名の上限（100 文字）に収まるよう、元の名前を必要に応じて短くする
        $base = $this->name;
        for ($n = 1; ; $n++) {
            $suffix = $n === 1 ? '（コピー）' : "（コピー {$n}）";
            $name = mb_substr($base, 0, 100 - mb_strlen($suffix)).$suffix;
            if (! self::where('name', $name)->exists()) {
                break;
            }
        }
        $copy->name = $name;

        return $copy;
    }

    /** この条件で実行したバックテスト（条件を削除しても結果は残り、条件 ID が null になる） */
    public function backtestRuns(): HasMany
    {
        return $this->hasMany(BacktestRun::class);
    }

    public function budgetPerStock(): int
    {
        return Budget::perStock($this->capital, $this->target_holdings);
    }

    public function maxPriceLimit(): int
    {
        return Budget::maxPrice($this->capital, $this->target_holdings);
    }

    /** 一覧用の買い MA 表示（例：5/25/75） */
    public function buyMaLabel(): string
    {
        return implode('/', array_column($this->buy_mas, 'period'));
    }

    /** 一覧用の売りの使用グループ表示（例：A・B） */
    public function sellGroupsLabel(): string
    {
        return implode('・', array_keys(array_filter([
            'A' => $this->sell_rank_enabled,
            'B' => $this->sell_ma_change_enabled,
            'C' => $this->sell_cross_enabled,
            'D' => $this->sell_trailing_enabled,
            'E' => $this->sell_time_enabled,
            'F' => $this->sell_bracket_enabled,
        ])));
    }

    /**
     * 並べる値の名前（例：MA65 の上昇率、値動きの大きさ（20 日）、売買代金）。日ごとの表の列の見出しなどに使う
     *
     * @param  array<string, mixed>  $snapshot  toSnapshot() の形（条件の写し）
     */
    public static function scoreName(array $snapshot): string
    {
        $period = $snapshot['score_period'] ?? null;

        return match ($snapshot['score_source'] ?? BacktestCondition::SCORE_MA_RATE) {
            BacktestCondition::SCORE_MA_SINGLE => "MA{$period} の上昇率",
            BacktestCondition::SCORE_VOLATILITY => "値動きの大きさ（{$period} 日）",
            BacktestCondition::SCORE_TURNOVER => $period === null ? '売買代金' : "売買代金（{$period} 営業日平均）",
            default => self::SCORE_SOURCES[$snapshot['score_source'] ?? BacktestCondition::SCORE_MA_RATE] ?? (string) $snapshot['score_source'],
        };
    }

    /** 並べ方の表示（例：売買代金の高い順） */
    public static function scoreLabel(array $snapshot): string
    {
        return self::scoreName($snapshot).'の'.(self::SCORE_ORDERS[$snapshot['score_order'] ?? BacktestCondition::ORDER_DESC] ?? '高い順');
    }

    /** 上下関係・抜け条件の左右の表示（'price' → 株価、期間 → MA25） */
    public static function lineLabel(int|string $line): string
    {
        return $line === BacktestCondition::PRICE ? '株価' : "MA{$line}";
    }

    /**
     * バックテスト実行時に結果側へ保存するスナップショット（docs/03 §2.3）。
     * 条件を後から編集・削除しても、過去の結果はこの内容で表示・再現する。
     *
     * @return array<string, mixed>
     */
    public function toSnapshot(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'capital' => $this->capital,
            'target_holdings' => $this->target_holdings,
            'buy_timing' => $this->buy_timing,
            'sell_timing' => $this->sell_timing,
            'memo' => $this->memo,
            'buy_mas' => $this->buy_mas,
            'buy_relations' => $this->buy_relations,
            'buy_crosses' => $this->buy_crosses ?? [],
            'buy_breakout' => $this->buy_breakout,
            'buy_volume' => $this->buy_volume,
            'buy_volatility' => $this->buy_volatility,
            'score_source' => $this->score_source ?? BacktestCondition::SCORE_MA_RATE,
            'score_period' => $this->score_period,
            'score_order' => $this->score_order ?? BacktestCondition::ORDER_DESC,
            'decision_frequency' => $this->decision_frequency ?? BacktestCondition::DECISION_DAILY,
            'cut_factors' => $this->cut_factors ?? [],
            'cut_pct' => $this->cut_pct,
            'price_filter' => $this->price_filter ?? BacktestCondition::PRICE_AFTER_ADJUSTED,
            'fill_cash' => (bool) $this->fill_cash,
            'hold_over_max' => (bool) $this->hold_over_max,
            'price_max' => $this->price_max,
            'price_min' => $this->price_min,
            'sell_rank_enabled' => $this->sell_rank_enabled,
            'sell_rank_n' => $this->sell_rank_n,
            'sell_ma_change_enabled' => $this->sell_ma_change_enabled,
            'sell_ma_changes' => $this->sell_ma_changes,
            'sell_cross_enabled' => $this->sell_cross_enabled,
            'sell_crosses' => $this->sell_crosses,
            'sell_trailing_enabled' => (bool) $this->sell_trailing_enabled,
            'sell_trailing_pct' => $this->sell_trailing_pct,
            'sell_time_enabled' => (bool) $this->sell_time_enabled,
            'sell_time_days' => $this->sell_time_days,
            'sell_bracket_enabled' => (bool) $this->sell_bracket_enabled,
            'sell_take_profit_pct' => $this->sell_take_profit_pct,
            'sell_stop_loss_pct' => $this->sell_stop_loss_pct,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}

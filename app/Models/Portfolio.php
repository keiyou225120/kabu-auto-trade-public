<?php

namespace App\Models;

use App\Domain\Backtest\BacktestCondition;
use App\Services\Backtest\BacktestTarget;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 運用 1 本（docs/06 §3・§9）：使う売買ルール・運用額・保有数・状態・持ち株・成績・最大 DD。
 * 証券会社の相手は種類で決まる：本番（live）は本物、試運転（trial）・確かめ（replay・check）は作り物（2026-11-24）
 */
class Portfolio extends Model
{
    public const KIND_LIVE = 'live';

    /** 過去の日付で毎日の判定を回した確かめ用（本番の帳簿とは分ける） */
    public const KIND_REPLAY = 'replay';

    /** 試運転：作り物の証券会社を相手に、毎日の流れを本番どおり回す（本番の突き合わせには入れない。2026-11-24） */
    public const KIND_TRIAL = 'trial';

    /** try-broker：作り物の証券会社で、過去の日付を送信・取り込み・突き合わせまで通して回した確かめ用 */
    public const KIND_CHECK = 'check';

    /** 画面で作れる種類（値 => 表示名）。作ったあとは変えない（帳簿が混ざらないように） */
    public const CREATABLE_KINDS = [self::KIND_LIVE => '本番（本物の証券会社）', self::KIND_TRIAL => '試運転（作り物の証券会社）'];

    public const KIND_LABELS = [self::KIND_LIVE => '本番', self::KIND_TRIAL => '試運転', self::KIND_REPLAY => '確かめ（replay）', self::KIND_CHECK => '確かめ（try-broker）'];

    /** 毎日の流れ（夕方・朝・取り込み）で回す種類 */
    public const SCHEDULED_KINDS = [self::KIND_LIVE, self::KIND_TRIAL];

    /** 作り物の証券会社を相手にする種類（テストデータのタブ・【テスト】のお知らせ） */
    public const TEST_KINDS = [self::KIND_TRIAL, self::KIND_REPLAY, self::KIND_CHECK];

    /** 状態：運用中／停止中（停止中は売りを続け、新規の買いだけ止める。2026-11-24） */
    public const STATUS_ACTIVE = 'active';

    public const STATUS_STOPPED = 'stopped';

    public const STOP_MANUAL = 'manual';

    public const STOP_DRAWDOWN = 'drawdown';

    public const STOP_FINISHED = 'finished';

    public const STOP_LABELS = [self::STOP_MANUAL => '手動', self::STOP_DRAWDOWN => '最大 DD', self::STOP_FINISHED => '回し終えた'];

    /** 最大 DD がこの値（%）まで下がったら、翌日から新規買いを止める */
    public const MAX_DRAWDOWN_PCT = -25.0;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['capital' => 'integer', 'holdings' => 'integer', 'dd_peak' => 'float',
            'condition_snapshot' => 'array', 'target' => 'array', 'csv_auto' => 'boolean'];
    }

    public function simulationCondition(): BelongsTo
    {
        return $this->belongsTo(SimulationCondition::class);
    }

    public function decisions(): HasMany
    {
        return $this->hasMany(PortfolioDecision::class);
    }

    public function months(): HasMany
    {
        return $this->hasMany(PortfolioMonth::class);
    }

    /** 使い始めたときの売買ルールの写しから作った条件 */
    public function condition(): BacktestCondition
    {
        return BacktestCondition::fromSnapshot($this->condition_snapshot);
    }

    /** 写しの売買ルールを画面に出す形（条件の内容の表示で使う） */
    public function snapshotCondition(): SimulationCondition
    {
        $attributes = $this->condition_snapshot;
        unset($attributes['id'], $attributes['updated_at']);

        return new SimulationCondition($attributes);
    }

    /** 対象（市場）。指定がなければプライム */
    public function targetSpec(): array
    {
        return $this->target ?? BacktestTarget::markets(['0111']);
    }

    /**
     * 売買ルールを使う・差し替える：写しを取り、運用額・保有数をルールの値にし、最大 DD の最高値をリセットする（保存はしない）
     */
    public function useCondition(SimulationCondition $condition): void
    {
        $this->simulation_condition_id = $condition->id;
        $this->condition_snapshot = $condition->toSnapshot();
        $this->capital = $condition->capital;
        $this->holdings = $condition->target_holdings;
        $this->dd_peak = null;
        $this->dd_reset_on = now()->toDateString();
    }

    public function isStopped(): bool
    {
        return $this->status === self::STATUS_STOPPED;
    }

    /** 本番以外（作り物の証券会社を相手にする運用）か */
    public function isTest(): bool
    {
        return $this->kind !== self::KIND_LIVE;
    }

    /** 停止中にする（売りは続け、新規の買いだけ止める） */
    public function stop(string $reason, string $date): void
    {
        $this->forceFill(['status' => self::STATUS_STOPPED, 'stop_reason' => $reason, 'stopped_on' => $date])->save();
    }

    /** 一覧に出す状態（例：停止中（最大 DD）） */
    public function statusLabel(): string
    {
        return $this->isStopped() ? '停止中（'.(self::STOP_LABELS[$this->stop_reason] ?? '手動').'）' : '運用中';
    }

    public function positions(): HasMany
    {
        return $this->hasMany(PortfolioPosition::class);
    }

    public function openPositions(): HasMany
    {
        return $this->positions()->where('status', PortfolioPosition::STATUS_OPEN);
    }

    public function plannedOrders(): HasMany
    {
        return $this->hasMany(PlannedOrder::class);
    }

    public function notifications(): HasMany
    {
        return $this->hasMany(Notification::class);
    }

    public function daily(): HasMany
    {
        return $this->hasMany(PortfolioDaily::class);
    }

    /** 1 銘柄の額 ＝ 運用額 ÷ 保有数 */
    public function slot(): float
    {
        return $this->capital / $this->holdings;
    }

    /** 株価の上限 ＝ 1 銘柄の額 ÷ 100 株（円未満切り捨て） */
    public function priceMax(): int
    {
        return intdiv(intdiv($this->capital, $this->holdings), 100);
    }
}

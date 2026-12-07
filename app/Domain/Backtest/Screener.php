<?php

namespace App\Domain\Backtest;

/**
 * 買いのスクリーニング・点数計算・ランキング（docs/02 §3.3〜3.4、03 §3.3 の 1〜3）
 */
final class Screener
{
    public function __construct(private readonly BacktestCondition $condition) {}

    /**
     * 判断日にデータがある銘柄をスクリーニングし、通過銘柄を順位順に返す。
     * 並び順：点数の高い順（並べ方の向きが低い順なら低い順）→ 銘柄コードの昇順。1 位から順位を付ける
     *
     * @param  array<string, PriceHistory>  $histories  銘柄コード => 判断日までの履歴（判断日にデータがある銘柄だけ）
     * @return list<array{code: string, rank: int, score: string, rates: array<int, string>, volume_ratio: ?string, volatility: ?string}>
     */
    public function rank(array $histories, ?int $day = null): array
    {
        $passed = [];
        foreach ($histories as $code => $history) {
            $result = $this->screen($history, $day);
            if ($result !== null) {
                $passed[] = ['code' => (string) $code] + $result;
            }
        }

        // 点数は切り捨てない並べ方もあるので、桁を落とさずに比べる。同点は向きによらず銘柄コードの小さい順
        $direction = $this->condition->scoreOrder === BacktestCondition::ORDER_ASC ? -1 : 1;
        usort($passed, fn ($x, $y) => $direction * Num::compare($y['score'], $x['score']) ?: strcmp($x['code'], $y['code']));

        // 並べた後は、画面・CSV・売買の理由に出す桁に丸める（切り捨てない並べ方だけ。売買代金は円の整数、それ以外は小数 2 桁）
        $display = fn (string $score) => $this->condition->truncatesScore() ? $score
            : Num::round($score, $this->condition->scoreSource === BacktestCondition::SCORE_TURNOVER ? 0 : 2);
        foreach ($passed as $i => &$stock) {
            $stock = ['code' => $stock['code'], 'rank' => $i + 1, 'score' => $display($stock['score']), 'rates' => $stock['rates'], 'volume_ratio' => $stock['volume_ratio'], 'volatility' => $stock['volatility']];
        }

        return $passed;
    }

    /**
     * 1 銘柄の判定。通過すれば点数と上昇率（と出来高倍率）、通過しなければ null
     *
     * @return array{score: string, rates: array<int, string>, volume_ratio: ?string, volatility: ?string}|null
     */
    /** @param  int|null  $day  判断日の市場の営業日の番号（売買代金の N 日平均で並べるときに使う） */
    public function screen(PriceHistory $history, ?int $day = null): ?array
    {
        $rates = [];
        $sum = '0';
        foreach ($this->condition->buyMas as $ma) {
            $rate = $history->rate($ma['period']);
            // MA を計算できない（履歴不足）銘柄は通過させない（暫定 T6）
            // 最低上昇率との比較は切り捨て前の値で行う（ちょうど等しければ通過）
            // 下限は空欄にできる（下限なし）
            if ($rate === null || (($ma['min_rate'] ?? null) !== null && Num::compare($rate, $ma['min_rate']) < 0)) {
                return null;
            }
            // 上限（任意）：上限ちょうどは通過しない（下限 ≦ 上昇率 ＜ 上限）
            if (($ma['max_rate'] ?? null) !== null && Num::compare($rate, $ma['max_rate']) >= 0) {
                return null;
            }
            $rates[$ma['period']] = $rate;
            $sum = bcadd($sum, bcmul($rate, $ma['weight'], Num::SCALE), Num::SCALE);
        }

        foreach ($this->condition->buyRelations as $relation) {
            // a ＞ b を厳密に比較する（等しければ不通過）。a・b は株価か MA
            $a = $history->value($relation['a']);
            $b = $history->value($relation['b']);
            if ($a === null || $b === null || Num::compare($a, $b) <= 0) {
                return null;
            }
        }

        foreach ($this->condition->buyCrosses as $i => $cross) {
            // 抜けた日が判断日を含む直近 days 日の中にあり、判断日まで X ＞ Y が続いていること
            $age = $history->crossAge($i);
            if ($age === null || $age > $cross['days']) {
                return null;
            }
        }

        // 高値を初めて更新した日が、判断日を含む直近 days 日の中にあること（docs/02 §3.2.2）
        $breakout = $this->condition->buyBreakout;
        if ($breakout !== null) {
            $age = $history->breakoutAge();
            if ($age === null || $age > $breakout['days']) {
                return null;
            }
        }

        // 出来高倍率 ≥ 最低倍率（docs/02 §3.2.3）。計算できない銘柄は通さない
        $ratio = $this->condition->volumePeriod() === null ? null : $history->volumeRatio();
        if ($this->condition->buyVolume !== null) {
            $min = $this->condition->buyVolume['min_ratio'];
            if ($ratio === null || ($min !== null && Num::compare($ratio, $min) < 0)) {
                return null;
            }
        }

        // 値動きの大きさ：下限 ≦ 値動き ＜ 上限（docs/02 §3.2.4）。計算できない銘柄は通さない
        $volatility = null;
        if ($this->condition->buyVolatility !== null) {
            $volatility = $history->volatility($this->condition->buyVolatility['period']);
            ['min' => $vmin, 'max' => $vmax] = $this->condition->buyVolatility;
            if ($volatility === null
                || ($vmin !== null && Num::compare($volatility, $vmin) < 0)
                || ($vmax !== null && Num::compare($volatility, $vmax) >= 0)) {
                return null;
            }
        }

        // 点数（並べる値）。合計以外の並べ方では MA の評価係数は使わない。値を出せない銘柄は候補から外す（docs/02 §3.4）
        $period = (int) $this->condition->scorePeriod;
        $score = match ($this->condition->scoreSource) {
            BacktestCondition::SCORE_VOLUME_RATIO => $ratio,
            BacktestCondition::SCORE_MA_SINGLE => $history->rate($period),
            BacktestCondition::SCORE_CHANGE_RATE => $history->changeRate(),
            BacktestCondition::SCORE_VOLATILITY => $history->volatility($period),
            // 売買代金：期間があれば市場の営業日で数えた N 日平均（小数の値を文字にして比べる。2026-11-19）、なければ判断日 1 日
            BacktestCondition::SCORE_TURNOVER => $this->condition->usesTurnoverAverage()
                ? self::decimal($history->turnoverAverage((int) $day, $period, BacktestCondition::turnoverMinDays($period)))
                : $history->turnover(),
            default => $sum,
        };
        if ($score === null) {
            return null;
        }

        // 今までの 2 つ（合計・出来高倍率）は、点数に対して 1 回だけ小数第 3 位以下を 0 方向に切り捨てる（docs/03 §5）。
        // 新しい並べ方は DB と並びを合わせるため、切り捨てずに並べる
        return [
            'score' => $this->condition->truncatesScore() ? Num::truncate($score, 2) : $score,
            'rates' => $rates, 'volume_ratio' => $ratio, 'volatility' => $volatility,
        ];
    }

    /** 小数（float）を、比べられる 10 進の文字にする（null はそのまま） */
    public static function decimal(?float $value): ?string
    {
        return $value === null ? null : sprintf('%.8F', $value);
    }
}

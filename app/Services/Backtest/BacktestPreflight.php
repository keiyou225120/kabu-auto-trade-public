<?php

namespace App\Services\Backtest;

use App\Domain\Backtest\BacktestCondition;
use App\Models\FetchDate;

/**
 * バックテストの実行前チェック（docs/03 §2.2）。データ欠損があれば実行させない。
 *
 * 営業日は fetch_dates のうち休場日（holiday）以外の日。遡り日数 L ＝ 最大 MA 期間 ＋ 1 営業日。
 * 「開始日から L 営業日さかのぼった日 〜 終了日」の全営業日が取得済み（done）であることを確かめる。
 */
final class BacktestPreflight
{
    /** @var list<array{date: string, status: string}>|null */
    private ?array $businessDays = null;

    /**
     * チェックして、実行に使う営業日の一覧（遡り期間を含む）を返す
     *
     * @return list<string>
     *
     * @throws BacktestStartException 実行できない理由（画面に表示する）
     */
    public function tradingDays(BacktestCondition $condition, string $startDate, string $endDate): array
    {
        if ($startDate >= $endDate) {
            throw new BacktestStartException('終了日は開始日より後の日付にしてください');
        }

        $days = $this->businessDays();
        $lookback = $condition->lookbackDays();
        $maxPeriod = $condition->maxPeriod();
        $purpose = $condition->buyCrosses === []
            ? "{$maxPeriod} 日 MA の計算"
            : "{$maxPeriod} 日 MA と「上に抜けてから○日以内」の判定";

        // 開始日・終了日が休場日なら、開始日は次の営業日、終了日は前の営業日に寄せる
        $startIndex = $this->firstIndexOnOrAfter($days, $startDate);
        $endIndex = $this->lastIndexOnOrBefore($days, $endDate);
        if ($startIndex === null || $endIndex === null || $startIndex >= $endIndex) {
            throw new BacktestStartException('指定した期間に、判断と約定ができる営業日が 2 日以上ありません。期間を広げてください'.$this->rangeHint($condition));
        }

        $fromIndex = $startIndex - $lookback;
        if ($fromIndex < 0) {
            throw new BacktestStartException("{$purpose}に {$lookback} 営業日分のデータが必要です。".$this->rangeHint($condition, true));
        }

        $range = array_slice($days, $fromIndex, $endIndex - $fromIndex + 1);
        $missing = array_values(array_filter($range, fn ($d) => $d['status'] !== FetchDate::STATUS_DONE));
        if ($missing !== []) {
            $first = $this->format($missing[0]['date']);
            $last = $this->format(end($missing)['date']);
            $period = $first === $last ? $first : "{$first}〜{$last}";
            throw new BacktestStartException("{$period} のうち ".count($missing).' 営業日が未取得です。データ管理画面で取得してから実行してください');
        }

        return array_column($range, 'date');
    }

    /**
     * 選べる最早の開始日と最遅の終了日の案内（docs/03 §2.2 の 6）。
     * 取得済みの営業日が続いている最も新しい区間から計算する
     *
     * @return array{earliest_start: string, latest_end: string, lookback: int}|null 選べる期間がなければ null
     */
    public function availableRange(BacktestCondition $condition): ?array
    {
        $days = $this->businessDays();
        $lookback = $condition->lookbackDays();

        // 末尾から、取得済みが途切れずに続く区間を探す
        $end = count($days) - 1;
        while ($end >= 0 && $days[$end]['status'] !== FetchDate::STATUS_DONE) {
            $end--;
        }
        $begin = $end;
        while ($begin > 0 && $days[$begin - 1]['status'] === FetchDate::STATUS_DONE) {
            $begin--;
        }

        // 開始日の前に L 営業日、開始日の後に少なくとも 1 営業日が必要
        if ($end < 0 || $begin + $lookback >= $end) {
            return null;
        }

        return ['earliest_start' => $days[$begin + $lookback]['date'], 'latest_end' => $days[$end]['date'], 'lookback' => $lookback];
    }

    private function rangeHint(BacktestCondition $condition, bool $startOnly = false): string
    {
        $range = $this->availableRange($condition);
        if ($range === null) {
            return '取得済みのデータが足りません。データ管理画面で取得してください';
        }

        return $startOnly
            ? '開始日を '.$this->format($range['earliest_start']).' 以降にしてください'
            : '（選択できる期間：'.$this->format($range['earliest_start']).'〜'.$this->format($range['latest_end']).'）';
    }

    /** @return list<array{date: string, status: string}> */
    private function businessDays(): array
    {
        return $this->businessDays ??= FetchDate::where('status', '!=', FetchDate::STATUS_HOLIDAY)
            ->orderBy('date')
            ->get(['date', 'status'])
            ->map(fn (FetchDate $d) => ['date' => $d->date, 'status' => $d->status])
            ->all();
    }

    private function firstIndexOnOrAfter(array $days, string $date): ?int
    {
        foreach ($days as $i => $day) {
            if ($day['date'] >= $date) {
                return $i;
            }
        }

        return null;
    }

    private function lastIndexOnOrBefore(array $days, string $date): ?int
    {
        for ($i = count($days) - 1; $i >= 0; $i--) {
            if ($days[$i]['date'] <= $date) {
                return $i;
            }
        }

        return null;
    }

    private function format(string $date): string
    {
        return str_replace('-', '/', $date);
    }
}

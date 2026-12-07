<?php

namespace App\Services\MarketData;

use App\Models\FetchDate;
use App\Services\JQuants\JQuantsClientInterface;

/**
 * 取得可能期間内の日付を fetch_dates に用意する。
 *  - 営業日：無ければ pending で作る（既にあれば状態を変えない）
 *  - 休場日：holiday にする（取得済み done の日は変えない）
 */
final class TradingCalendarSync
{
    public function __construct(private readonly JQuantsClientInterface $client) {}

    public function sync(FetchRange $range): void
    {
        $from = $range->from->toDateString();
        $to = $range->to->toDateString();

        $days = config('services.jquants.use_calendar')
            ? $this->client->tradingCalendar($from, $to)
            : $this->weekdays($range);

        $existing = FetchDate::whereBetween('date', [$from, $to])->pluck('status', 'date')
            ->mapWithKeys(fn ($status, $date) => [substr((string) $date, 0, 10) => $status]);

        $now = now();
        $inserts = [];

        foreach ($days as $date => $isBusinessDay) {
            $status = $existing[$date] ?? null;

            if ($status === null) {
                $inserts[] = [
                    'date' => $date,
                    'status' => $isBusinessDay ? FetchDate::STATUS_PENDING : FetchDate::STATUS_HOLIDAY,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            } elseif (! $isBusinessDay && $status !== FetchDate::STATUS_DONE && $status !== FetchDate::STATUS_HOLIDAY) {
                FetchDate::where('date', $date)->update(['status' => FetchDate::STATUS_HOLIDAY, 'error_message' => null, 'updated_at' => $now]);
            }
        }

        foreach (array_chunk($inserts, 500) as $chunk) {
            FetchDate::insert($chunk);
        }
    }

    /** カレンダー API を使わない場合：平日をすべて候補にする（休場日は 0 件で判定） */
    private function weekdays(FetchRange $range): array
    {
        $days = [];
        for ($d = $range->from; $d->lte($range->to); $d = $d->addDay()) {
            $days[$d->toDateString()] = ! $d->isWeekend();
        }

        return $days;
    }
}

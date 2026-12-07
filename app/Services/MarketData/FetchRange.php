<?php

namespace App\Services\MarketData;

use Carbon\CarbonImmutable;

/**
 * 取得可能期間の判定（暫定：無料プランは「直近 12 週間を除く過去約 2 年」）。
 * 実 API キー取得後に実際のレスポンスで確かめ、config/services.php の値を調整する。
 */
final class FetchRange
{
    public function __construct(
        public readonly CarbonImmutable $from,
        public readonly CarbonImmutable $to,
    ) {}

    /**
     * @param  CarbonImmutable|null  $now  今の日時（テスト用）。その日の日足の公開時刻（services.jquants.publish_time）より前なら、
     *   今日は取得の対象にしない（まだ公開されていないので「失敗」にしないため。2026-11-18）
     */
    public static function current(?CarbonImmutable $now = null): self
    {
        $now ??= CarbonImmutable::now('Asia/Tokyo');
        $today = $now->startOfDay();
        $to = $today->subWeeks((int) config('services.jquants.delay_weeks'));
        if ($to->equalTo($today) && $now->format('H:i') < config('services.jquants.publish_time')) {
            $to = $to->subDay();
        }

        return new self($today->subYears((int) config('services.jquants.history_years')), $to);
    }
}

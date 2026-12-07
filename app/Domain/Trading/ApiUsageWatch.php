<?php

namespace App\Domain\Trading;

/**
 * API の利用条件の見張り（docs/06 §7）。kabuステーション API は「直近約 3 か月に約定 1 回以上」が条件なので、
 * 最後の約定から WARN_DAYS 日で注意、DANGER_DAYS 日で重いお知らせにする。
 * 日数は、アプリの最後の約定と、手で約定した日（利用者が記録したもの）の新しい方から数える（2026-11-13 利用者の提案）
 */
final class ApiUsageWatch
{
    public const WARN_DAYS = 60;

    public const DANGER_DAYS = 75;

    /**
     * @param  list<string|null>  $dates  数え始めの候補（アプリの最後の約定・手で約定した日・運用を作った日）。新しいものを使う
     * @return array{since: ?string, days: ?int, level: ?string}  level は warn / danger / null
     */
    public static function check(array $dates, string $today): array
    {
        $dates = array_filter($dates);
        if ($dates === []) {
            return ['since' => null, 'days' => null, 'level' => null];
        }
        $since = max($dates);
        $days = (int) (new \DateTimeImmutable($since))->diff(new \DateTimeImmutable($today))->format('%r%a');
        $level = $days >= self::DANGER_DAYS ? 'danger' : ($days >= self::WARN_DAYS ? 'warn' : null);

        return ['since' => $since, 'days' => $days, 'level' => $level];
    }
}

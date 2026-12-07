<?php

namespace App\Services\JQuants;

/**
 * 再試行の待ち時間（docs/01 §5）。無限には再試行しない。
 *  - 429：60 → 120 → 300 秒待って再試行（3回まで）
 *  - 通信エラー・5xx：15 → 30 → 60 秒待って再試行（3回まで）
 */
final class RetryPolicy
{
    public const KIND_RATE_LIMIT = 'rate_limit';

    public const KIND_TRANSIENT = 'transient';

    /** @var array<string, int[]> */
    private const WAITS = [
        self::KIND_RATE_LIMIT => [60, 120, 300],
        self::KIND_TRANSIENT => [15, 30, 60],
    ];

    /**
     * @param  int  $retryNumber  これから行う再試行が何回目か（1始まり）
     * @return int|null 待つ秒数。null なら再試行しない（上限超過）
     */
    public function waitSeconds(string $kind, int $retryNumber): ?int
    {
        return self::WAITS[$kind][$retryNumber - 1] ?? null;
    }

    public function maxRetries(string $kind): int
    {
        return count(self::WAITS[$kind]);
    }
}

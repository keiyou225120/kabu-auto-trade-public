<?php

namespace App\Services\JQuants;

use Illuminate\Contracts\Cache\Repository as Cache;

/**
 * リクエスト間隔の制御（docs/01 §5：最低 13 秒）。
 *
 * 前回送信時刻をキャッシュに保存するので、ジョブが日付ごとに分かれていても
 * ジョブをまたいで間隔が守られる。ページングの追加リクエストもここを通す。
 */
final class RateLimiter
{
    private const CACHE_KEY = 'jquants:last_request_at';

    public function __construct(
        private readonly Clock $clock,
        private readonly Waiter $waiter,
        private readonly Cache $cache,
        private readonly float $intervalSeconds = 13.0,
    ) {}

    /** 次のリクエストを送ってよい時刻まで待ち、送信時刻を記録する */
    public function waitForSlot(?WaitObserver $observer = null): void
    {
        $last = $this->cache->get(self::CACHE_KEY);

        if ($last !== null) {
            $waitSeconds = ((float) $last + $this->intervalSeconds) - $this->clock->now();
            if ($waitSeconds > 0) {
                $this->waiter->wait($waitSeconds, $observer);
            }
        }

        // 1日あれば十分（それ以上空いていれば待つ必要はない）
        $this->cache->put(self::CACHE_KEY, $this->clock->now(), 86400);
    }
}

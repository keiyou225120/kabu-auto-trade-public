<?php

namespace Tests\Unit\JQuants;

use App\Services\JQuants\RateLimiter;
use App\Services\JQuants\RetryPolicy;
use App\Services\JQuants\Waiter;
use App\Services\JQuants\WaitObserver;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeClock;

class RateLimiterTest extends TestCase
{
    public function test_初回は待たず2回目以降は13秒間隔を空ける(): void
    {
        $clock = new FakeClock;
        $limiter = new RateLimiter($clock, new Waiter($clock), new Repository(new ArrayStore), 13);

        $limiter->waitForSlot();
        $this->assertSame(0.0, $clock->totalSlept());

        $limiter->waitForSlot();
        $this->assertEqualsWithDelta(13.0, $clock->totalSlept(), 0.001);

        // 5 秒経ってからなら残り 8 秒だけ待つ
        $clock->time += 5;
        $limiter->waitForSlot();
        $this->assertEqualsWithDelta(21.0, $clock->totalSlept(), 0.001);
    }

    public function test_十分時間が空いていれば待たない(): void
    {
        $clock = new FakeClock;
        $limiter = new RateLimiter($clock, new Waiter($clock), new Repository(new ArrayStore), 13);

        $limiter->waitForSlot();
        $clock->time += 60;
        $limiter->waitForSlot();

        $this->assertSame(0.0, $clock->totalSlept());
    }

    public function test_キャッシュを共有すれば別インスタンス（別ジョブ）でも間隔が守られる(): void
    {
        $clock = new FakeClock;
        $cache = new Repository(new ArrayStore);

        (new RateLimiter($clock, new Waiter($clock), $cache, 13))->waitForSlot();
        (new RateLimiter($clock, new Waiter($clock), $cache, 13))->waitForSlot();

        $this->assertEqualsWithDelta(13.0, $clock->totalSlept(), 0.001);
    }

    public function test_長い待機は10秒ごとに区切って通知する(): void
    {
        $clock = new FakeClock;
        $observer = new class implements WaitObserver
        {
            public int $waits = 0;

            public function onWait(): void
            {
                $this->waits++;
            }

            public function onRetry(string $message): void {}

            public function onRecovered(): void {}
        };

        (new Waiter($clock, 10))->wait(25, $observer);

        $this->assertSame([10.0, 10.0, 5.0], $clock->sleeps);
        $this->assertSame(4, $observer->waits); // 各区切りの前 3 回 + 最後に 1 回
    }

    public function test_再試行の待ち時間は429で60_120_300秒_通信エラーは3回まで(): void
    {
        $policy = new RetryPolicy;

        $this->assertSame(60, $policy->waitSeconds(RetryPolicy::KIND_RATE_LIMIT, 1));
        $this->assertSame(120, $policy->waitSeconds(RetryPolicy::KIND_RATE_LIMIT, 2));
        $this->assertSame(300, $policy->waitSeconds(RetryPolicy::KIND_RATE_LIMIT, 3));
        $this->assertNull($policy->waitSeconds(RetryPolicy::KIND_RATE_LIMIT, 4));

        $this->assertNotNull($policy->waitSeconds(RetryPolicy::KIND_TRANSIENT, 3));
        $this->assertNull($policy->waitSeconds(RetryPolicy::KIND_TRANSIENT, 4));
    }
}

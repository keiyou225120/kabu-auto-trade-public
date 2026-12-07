<?php

namespace App\Services\JQuants;

/**
 * 指定秒数を「小分けにして」待つ。
 * 長い待機（429 の 300 秒など）の間も、区切りごとに WaitObserver::onWait() を呼び、
 * ハートビート更新と中止要求の確認ができるようにする。
 */
final class Waiter
{
    public function __construct(
        private readonly Clock $clock,
        private readonly float $chunkSeconds = 10.0,
    ) {}

    public function wait(float $seconds, ?WaitObserver $observer = null): void
    {
        $remaining = $seconds;

        while ($remaining > 0) {
            $observer?->onWait();
            $step = min($this->chunkSeconds, $remaining);
            $this->clock->sleep($step);
            $remaining -= $step;
        }

        $observer?->onWait();
    }
}

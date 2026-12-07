<?php

namespace Tests\Support;

use App\Services\JQuants\Clock;

/**
 * テスト用の時計。sleep しても実際には眠らず、時刻だけ進めて待った秒数を記録する
 */
final class FakeClock implements Clock
{
    /** @var float[] */
    public array $sleeps = [];

    public function __construct(public float $time = 1_000_000.0) {}

    public function now(): float
    {
        return $this->time;
    }

    public function sleep(float $seconds): void
    {
        $this->sleeps[] = $seconds;
        $this->time += $seconds;
    }

    public function totalSlept(): float
    {
        return array_sum($this->sleeps);
    }
}

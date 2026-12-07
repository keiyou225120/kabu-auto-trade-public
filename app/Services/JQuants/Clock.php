<?php

namespace App\Services\JQuants;

/**
 * 時刻の取得と待機。テストでは FakeClock に差し替えて実際には眠らない。
 */
interface Clock
{
    /** 現在時刻（秒、小数あり） */
    public function now(): float;

    public function sleep(float $seconds): void;
}

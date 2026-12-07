<?php

namespace Tests\Unit\Backtest;

use App\Domain\Backtest\BracketJudge;
use PHPUnit\Framework\TestCase;

/**
 * 売り F：利確・損切りの日中判定（docs/02 §4 F）。買値 1000、利確 10%（線 1100）、損切り 5%（線 950）
 */
class BracketJudgeTest extends TestCase
{
    private function judge(?string $take = '10', ?string $stop = '5'): BracketJudge
    {
        return new BracketJudge($take, $stop);
    }

    private function assertHit(?array $hit, string $kind, string $price, bool $gap): void
    {
        $this->assertNotNull($hit);
        $this->assertSame([$kind, $gap], [$hit['kind'], $hit['gap']]);
        $this->assertSame(0, bccomp($price, $hit['price'], 6), "売値 {$hit['price']}");
    }

    public function test_線に届かなければ売らない(): void
    {
        $this->assertNull($this->judge()->judge('1000', '1000', '1099', '951'));
    }

    public function test_高値が利確の線に届けば線の値段で売る(): void
    {
        $this->assertHit($this->judge()->judge('1000', '1010', '1100', '1000'), BracketJudge::TAKE, '1100', false);
    }

    public function test_安値が損切りの線に届けば線の値段で売る(): void
    {
        $this->assertHit($this->judge()->judge('1000', '990', '1000', '950'), BracketJudge::STOP, '950', false);
    }

    public function test_寄付で線を越えていたら寄付の値段で売る(): void
    {
        $this->assertHit($this->judge()->judge('1000', '900', '960', '880'), BracketJudge::STOP, '900', true);
        $this->assertHit($this->judge()->judge('1000', '1200', '1250', '1150'), BracketJudge::TAKE, '1200', true);
    }

    public function test_同じ日に両方届いたら損切りが先(): void
    {
        $this->assertHit($this->judge()->judge('1000', '1000', '1200', '900'), BracketJudge::STOP, '950', false);
    }

    public function test_利確だけ損切りだけでも使える(): void
    {
        $this->assertNull($this->judge('10', null)->judge('1000', '1000', '1050', '500'));
        $this->assertHit($this->judge(null, '5')->judge('1000', '1000', '2000', '940'), BracketJudge::STOP, '950', false);
    }

    public function test_高値安値がない日は判定しない(): void
    {
        $this->assertNull($this->judge()->judge('1000', null, null, null));
    }
}

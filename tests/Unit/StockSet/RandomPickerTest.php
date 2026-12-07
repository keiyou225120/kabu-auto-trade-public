<?php

namespace Tests\Unit\StockSet;

use App\Domain\StockSet\RandomPicker;
use PHPUnit\Framework\TestCase;

class RandomPickerTest extends TestCase
{
    private function codes(int $n): array
    {
        return array_map(fn ($i) => sprintf('%04d0', 1000 + $i), range(1, $n));
    }

    public function test_同じ種と同じ候補なら同じ銘柄を選び候補の並び順には左右されない(): void
    {
        $codes = $this->codes(100);
        $first = RandomPicker::pick($codes, 10, 12345);

        $this->assertCount(10, $first);
        $this->assertSame($first, RandomPicker::pick(array_reverse($codes), 10, 12345));
        $this->assertNotSame($first, RandomPicker::pick($codes, 10, 54321));
        $this->assertSame($first, array_values(array_unique($first)));
        $sorted = $first;
        sort($sorted);
        $this->assertSame($sorted, $first); // コードの順で返す
    }

    public function test_候補より多い件数なら全部(): void
    {
        $this->assertCount(5, RandomPicker::pick($this->codes(5), 10, 1));
    }

    public function test_重ならないようにK組に分け件数の差は1件以内で再現できる(): void
    {
        $codes = $this->codes(23);
        $groups = RandomPicker::split($codes, 4, 777);

        $this->assertCount(4, $groups);
        $this->assertSame([6, 6, 6, 5], array_map('count', $groups));
        $all = array_merge(...$groups);
        sort($all);
        $this->assertSame($codes, $all); // 全部入って、重なりもない
        $this->assertSame($groups, RandomPicker::split(array_reverse($codes), 4, 777));
    }
}

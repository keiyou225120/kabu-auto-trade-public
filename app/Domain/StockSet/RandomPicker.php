<?php

namespace App\Domain\StockSet;

use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * 銘柄の無作為な選び方・組分け（docs/01 §10）。乱数の種が同じで、渡す候補（の順番）が同じなら、いつも同じ結果になる。
 * 候補は先に銘柄コードの順に並べ直すので、画面での並べ替えには左右されない
 */
final class RandomPicker
{
    /** 種を決める（画面で空欄のとき）。記録して、あとで同じ選び方を再現できるようにする */
    public static function newSeed(): int
    {
        return random_int(1, 2_147_483_647);
    }

    /**
     * 候補から $count 件を選ぶ（結果は銘柄コードの順）
     *
     * @param  list<string>  $codes
     * @return list<string>
     */
    public static function pick(array $codes, int $count, int $seed): array
    {
        $picked = array_slice(self::shuffle($codes, $seed), 0, max(0, $count));
        sort($picked, SORT_STRING);

        return $picked;
    }

    /**
     * 候補を重ならないように $groups 組に分ける。並べ替えた順に 1 組目・2 組目…と 1 件ずつ配るので、組の件数の差は 1 件以内
     *
     * @param  list<string>  $codes
     * @return list<list<string>> 各組は銘柄コードの順
     */
    public static function split(array $codes, int $groups, int $seed): array
    {
        $result = array_fill(0, $groups, []);
        foreach (self::shuffle($codes, $seed) as $i => $code) {
            $result[$i % $groups][] = $code;
        }
        foreach ($result as &$group) {
            sort($group, SORT_STRING);
        }

        return $result;
    }

    /** @param  list<string>  $codes */
    private static function shuffle(array $codes, int $seed): array
    {
        $codes = array_values(array_unique($codes));
        sort($codes, SORT_STRING);

        return (new Randomizer(new Mt19937($seed)))->shuffleArray($codes);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 銘柄セット（docs/01 §10）。中の銘柄（stock_set_items）は作った後は変えない。名前とメモは変えてよい
 */
class StockSet extends Model
{
    public const METHOD_MANUAL = 'manual';

    public const METHOD_RANDOM = 'random';

    public const METHOD_MIXED = 'mixed';

    public const METHOD_SPLIT = 'split';

    protected $guarded = [];

    public function items(): HasMany
    {
        return $this->hasMany(StockSetItem::class);
    }

    /** @return list<string> 銘柄コード（コードの順） */
    public function codes(): array
    {
        return $this->items()->orderBy('code')->pluck('code')->all();
    }

    /** 一覧に出す作り方（例：無作為に 100 件（種 12345）、無作為に 20 件（種 12345）＋手で選んだ 2 件、5 組に分けた 2 組目（種 12345）） */
    public function methodLabel(): string
    {
        return match ($this->method) {
            self::METHOD_RANDOM => "無作為に {$this->random_count} 件（種 {$this->seed}）",
            self::METHOD_MIXED => "無作為に {$this->random_count} 件（種 {$this->seed}）＋手で選んだ ".($this->stock_count - $this->random_count).' 件',
            self::METHOD_SPLIT => "{$this->group_count} 組に分けた {$this->group_no} 組目（種 {$this->seed}）",
            default => '手で選んだ',
        };
    }
}

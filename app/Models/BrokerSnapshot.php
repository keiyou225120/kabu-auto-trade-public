<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 証券会社から取り込んだ持ち株・現金と、帳簿との突き合わせの結果（docs/06 §6） */
class BrokerSnapshot extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['positions' => 'array', 'reconciliation' => 'array', 'matched' => 'boolean', 'cash' => 'float', 'holdings_value' => 'float', 'taken_at' => 'datetime'];
    }
}

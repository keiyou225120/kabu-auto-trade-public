<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 毎日の処理 1 回（夕方・朝・取り込み。docs/06 §5） */
class DailyRun extends Model
{
    public const KIND_EVENING = 'evening';

    public const KIND_MORNING = 'morning';

    public const KIND_IMPORT = 'import';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['summary' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime'];
    }
}

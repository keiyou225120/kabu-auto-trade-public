<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 日付ごとの取得状況
 */
class FetchDate extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_DONE = 'done';

    public const STATUS_FAILED = 'failed';

    public const STATUS_HOLIDAY = 'holiday';

    protected $guarded = [];

    // date 型カラムは 'Y-m-d' の文字列のまま扱う（時刻付きで保存されるのを避けるためキャストしない）
    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function fetchRun(): BelongsTo
    {
        return $this->belongsTo(FetchRun::class);
    }
}

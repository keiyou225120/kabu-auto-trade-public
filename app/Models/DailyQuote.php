<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 日足（調整前は API の値、調整後は DB 側で再計算した値）
 */
class DailyQuote extends Model
{
    protected $guarded = [];

    // date カラムは 'Y-m-d' の文字列のまま扱う（Carbon にキャストすると時刻付きで保存され、日付の一致検索がずれるため）
}

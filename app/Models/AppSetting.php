<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 口座全体の設定（キーと値。docs/06 §7） */
class AppSetting extends Model
{
    /** 手で約定した日（アプリの外での約定。API の利用条件の日数をここから数え直す） */
    public const MANUAL_FILL_ON = 'manual_fill_on';

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = [];

    public static function read(string $key): ?string
    {
        return self::find($key)?->getAttribute('value');
    }

    public static function put(string $key, ?string $value): void
    {
        self::updateOrCreate(['key' => $key], ['value' => $value]);
    }
}

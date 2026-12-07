<?php

namespace App\Support;

/** J-Quants の 17 業種コード（stocks.sector17_code）の名前 */
final class Sector17
{
    public const NAMES = [
        '1' => '食品', '2' => 'エネルギー資源', '3' => '建設・資材', '4' => '素材・化学', '5' => '医薬品', '6' => '自動車・輸送機',
        '7' => '鉄鋼・非鉄', '8' => '機械', '9' => '電機・精密', '10' => '情報通信・サービスその他', '11' => '電気・ガス',
        '12' => '運輸・物流', '13' => '商社・卸売', '14' => '小売', '15' => '銀行', '16' => '金融（除く銀行）', '17' => '不動産',
    ];

    public static function name(?string $code): string
    {
        return self::NAMES[(string) $code] ?? ($code === null || $code === '' ? '不明' : $code);
    }
}

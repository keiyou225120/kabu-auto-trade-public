<?php

namespace App\Domain\MarketData;

/**
 * 普通株かどうかの判定（2026-10-26 利用者確認済みの提案ルール）
 *
 * 次の3つをすべて満たすものを普通株とする。
 *  1. 市場区分がプライム／スタンダード／グロース（ETF・REIT 等は「その他」市場）。2022-04-04 の再編より前の区分
 *     （東証一部・二部・マザーズ・JASDAQ）も株の市場として同じに扱う（過去の銘柄一覧を取り込むため。2026-11-18）
 *  2. 33業種コードが「その他（9999）」でない
 *  3. 5桁コードの末尾が 0（優先株などは 0 以外）
 *
 * J-Quants の実データで例外が見つかったらここを調整する。
 */
final class CommonStockClassifier
{
    /** J-Quants の市場コード：0111 プライム、0112 スタンダード、0113 グロース */
    public const TARGET_MARKET_CODES = ['0111', '0112', '0113'];

    /** 再編より前の株の市場：0101 東証一部、0102 東証二部、0104 マザーズ、0106 JASDAQ スタンダード、0107 JASDAQ グロース */
    public const OLD_MARKET_CODES = ['0101', '0102', '0104', '0106', '0107'];

    /**
     * その日にその市場だったとみなす区分（「その日の区分」で絞るとき。2026-11-18 利用者決定）。
     * 再編より前は、東証一部をプライム相当とする。スタンダード・グロースは今の区分だけ
     */
    public const EQUIVALENT_MARKETS = ['0111' => ['0111', '0101'], '0112' => ['0112'], '0113' => ['0113']];

    /** @return list<string> */
    public static function equivalents(string $marketCode): array
    {
        return self::EQUIVALENT_MARKETS[$marketCode] ?? [$marketCode];
    }

    public const OTHER_SECTOR33_CODE = '9999';

    public function isCommonStock(string $code, ?string $marketCode, ?string $sector33Code): bool
    {
        if (! in_array($marketCode, [...self::TARGET_MARKET_CODES, ...self::OLD_MARKET_CODES], true)) {
            return false;
        }

        if ($sector33Code === null || $sector33Code === self::OTHER_SECTOR33_CODE) {
            return false;
        }

        return strlen($code) === 5 && str_ends_with($code, '0');
    }
}

<?php

namespace App\Services\JQuants;

use App\Services\JQuants\Exceptions\InvalidResponseException;

/**
 * J-Quants V2 の項目名 → アプリ側の名前への変換。
 *
 * API の項目名は公式ドキュメントからの推定を含むため、実 API キー取得後に
 * 実際のレスポンスと突き合わせて確認する（ずれていたらこのクラスだけ直せばよい）。
 */
final class JQuantsResponseMapper
{
    /**
     * @param  array<string, mixed>  $item  /v2/equities/master の data 1件
     */
    public function stock(array $item): array
    {
        $code = $this->required($item, 'Code');

        return [
            'code' => (string) $code,
            'name' => (string) ($item['CoName'] ?? ''),
            'market_code' => $this->stringOrNull($item['Mkt'] ?? null),
            'market_name' => $this->stringOrNull($item['MktNm'] ?? null),
            'sector17_code' => $this->stringOrNull($item['S17'] ?? null),
            'sector33_code' => $this->stringOrNull($item['S33'] ?? null),
            'scale_category' => $this->stringOrNull($item['ScaleCat'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $item  /v2/markets/calendar の data 1件
     * @return array{0: string, 1: bool} [日付, 営業日か]
     */
    public function calendarDay(array $item): array
    {
        $date = $this->date($this->required($item, 'Date'));
        // HolDiv：0 非営業日、1 営業日、2 半日立会日、3 非営業日（祝日取引あり）
        $holDiv = (string) $this->required($item, 'HolDiv');

        return [$date, in_array($holDiv, ['1', '2'], true)];
    }

    /**
     * @param  array<string, mixed>  $item  /v2/equities/bars/daily の data 1件
     */
    public function dailyQuote(array $item): array
    {
        return [
            'code' => (string) $this->required($item, 'Code'),
            'date' => $this->date($this->required($item, 'Date')),
            'open' => $item['O'] ?? null,
            'high' => $item['H'] ?? null,
            'low' => $item['L'] ?? null,
            'close' => $item['C'] ?? null,
            'volume' => $item['Vo'] ?? null,
            'turnover_value' => $item['Va'] ?? null,
            'adj_factor' => $item['AdjFactor'] ?? 1,
            // 答え合わせ用に API の調整後終値も持っておく（DB には保存しない）
            'api_adj_close' => $item['AdjC'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $item  /v2/indices/bars/daily/topix の data 1件
     */
    public function topixDay(array $item): array
    {
        return [
            'date' => $this->date($this->required($item, 'Date')),
            'open' => $item['O'] ?? null,
            'high' => $item['H'] ?? null,
            'low' => $item['L'] ?? null,
            'close' => $item['C'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $item  /v2/fins/summary の data 1件。全項目は raw にそのまま残す
     */
    public function finsSummary(array $item): array
    {
        return [
            'code' => (string) $this->required($item, 'Code'),
            'disc_no' => (string) $this->required($item, 'DiscNo'),
            'disc_date' => $this->date($this->required($item, 'DiscDate')),
            'disc_time' => $this->stringOrNull($item['DiscTime'] ?? null),
            'doc_type' => $this->stringOrNull($item['DocType'] ?? null),
            'cur_per_type' => $this->stringOrNull($item['CurPerType'] ?? null),
            'cur_fy_st' => ($item['CurFYSt'] ?? '') === '' ? null : $this->date($item['CurFYSt']),
            'cur_fy_en' => ($item['CurFYEn'] ?? '') === '' ? null : $this->date($item['CurFYEn']),
            'raw' => $item,
        ];
    }

    private function required(array $item, string $key): mixed
    {
        if (! array_key_exists($key, $item) || $item[$key] === null || $item[$key] === '') {
            throw new InvalidResponseException("レスポンスに {$key} がありません");
        }

        return $item[$key];
    }

    private function stringOrNull(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : (string) $value;
    }

    /** "2026-01-05" / "20260105" のどちらでも Y-m-d にする */
    private function date(mixed $value): string
    {
        $value = (string) $value;

        if (preg_match('/^\d{8}$/', $value)) {
            return substr($value, 0, 4).'-'.substr($value, 4, 2).'-'.substr($value, 6, 2);
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return $value;
        }

        throw new InvalidResponseException('日付の形式が不正です');
    }
}

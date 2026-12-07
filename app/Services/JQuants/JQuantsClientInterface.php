<?php

namespace App\Services\JQuants;

/**
 * J-Quants との通信の約束事。
 * 取得ジョブはこのインターフェースだけに依存し、中身は本物（JQuantsClient）と
 * フェイク（FakeJQuantsClient）を設定で差し替える。
 *
 * 返す配列は JQuantsResponseMapper で API の項目名からアプリ側の名前に揃えたもの。
 */
interface JQuantsClientInterface
{
    /**
     * 上場銘柄一覧
     *
     * @return array<int, array{code: string, name: string, market_code: ?string, market_name: ?string, sector17_code: ?string, sector33_code: ?string, scale_category: ?string}>
     */
    public function listedStocks(?string $date = null): array;

    /**
     * 取引カレンダー
     *
     * @return array<string, bool> 日付(Y-m-d) => 営業日なら true
     */
    public function tradingCalendar(string $from, string $to): array;

    /**
     * ある日の全銘柄の日足（全ページ）
     *
     * @return array<int, array{code: string, date: string, open: mixed, high: mixed, low: mixed, close: mixed, volume: mixed, turnover_value: mixed, adj_factor: mixed, api_adj_close: mixed}>
     */
    public function dailyQuotes(string $date): array;

    /**
     * ある銘柄の期間の日足（調整後価格の答え合わせ用）
     *
     * @return array<int, array{code: string, date: string, open: mixed, high: mixed, low: mixed, close: mixed, volume: mixed, turnover_value: mixed, adj_factor: mixed, api_adj_close: mixed}>
     */
    public function dailyQuotesByCode(string $code, string $from, string $to): array;

    /**
     * TOPIX の日足（期間。2026-11-20）
     *
     * @return array<int, array{date: string, open: mixed, high: mixed, low: mixed, close: mixed}>
     */
    public function topixDaily(string $from, string $to): array;

    /**
     * ある開示日の財務情報のサマリー（全銘柄。2026-11-20）
     *
     * @return array<int, array{code: string, disc_no: string, disc_date: string, disc_time: ?string, doc_type: ?string, cur_per_type: ?string, cur_fy_st: ?string, cur_fy_en: ?string, raw: array<string, mixed>}>
     */
    public function finsSummary(string $date): array;

    /** 待機中の進捗通知先を設定する（ハートビート更新・中止チェック・再試行表示） */
    public function setObserver(?WaitObserver $observer): void;
}

<?php

namespace App\Services\JQuants;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * API キーなしで開発・テストするためのフェイク。
 *
 * いつ呼んでも同じダミーデータを返す（日付と銘柄コードから計算で作る）。
 *  - 普通株 4 銘柄、ETF 1 銘柄、優先株 1 銘柄
 *  - 10020 は SPLIT_DATE に 1:2 分割（その日から調整前価格が半分、adj_factor = 0.5）
 *  - 土日と年末年始（12/31〜1/3）は休場
 *
 * テストでは failOn() で特定の日付に例外を起こせる（'topix'・'fins' を渡すと TOPIX・財務サマリーの取得で例外）。
 */
final class FakeJQuantsClient implements JQuantsClientInterface
{
    public const SPLIT_CODE = '10020';

    public const SPLIT_DATE = '2025-06-02';

    private const STOCKS = [
        ['code' => '10010', 'name' => 'サンプル製造A', 'market_code' => '0111', 'market_name' => 'プライム', 'sector17_code' => '6', 'sector33_code' => '3650', 'scale_category' => 'TOPIX Mid400', 'base' => 2500],
        ['code' => '10020', 'name' => 'サンプル情報B（分割あり）', 'market_code' => '0111', 'market_name' => 'プライム', 'sector17_code' => '10', 'sector33_code' => '5250', 'scale_category' => 'TOPIX Small 1', 'base' => 4000],
        ['code' => '10030', 'name' => 'サンプル小売C', 'market_code' => '0112', 'market_name' => 'スタンダード', 'sector17_code' => '14', 'sector33_code' => '6100', 'scale_category' => 'TOPIX Small 2', 'base' => 800],
        ['code' => '10040', 'name' => 'サンプルバイオD', 'market_code' => '0113', 'market_name' => 'グロース', 'sector17_code' => '5', 'sector33_code' => '3250', 'scale_category' => '-', 'base' => 450],
        ['code' => '13060', 'name' => 'サンプルETF', 'market_code' => '0109', 'market_name' => 'その他', 'sector17_code' => '99', 'sector33_code' => '9999', 'scale_category' => '-', 'base' => 3000],
        ['code' => '10055', 'name' => 'サンプル製造A 第1種優先株', 'market_code' => '0111', 'market_name' => 'プライム', 'sector17_code' => '6', 'sector33_code' => '3650', 'scale_category' => '-', 'base' => 1200],
    ];

    /** @var array<string, Throwable> */
    private array $failures = [];

    /** @var string[] */
    private array $calls = [];

    /** @var string[] 日足を 0 件で返す日付 */
    private array $emptyDates = [];

    /** @var (callable(string): void)|null */
    private $dailyQuotesHook = null;

    private ?WaitObserver $observer = null;

    /** @var array<string, array<int, array<string, mixed>>> テスト用に足した開示 */
    private array $extraFins = [];

    public function __construct(private readonly float $delaySeconds = 0.0) {}

    public function setObserver(?WaitObserver $observer): void
    {
        $this->observer = $observer;
    }

    /** テスト用：この日付の日足取得で例外を投げる */
    public function failOn(string $date, Throwable $exception): self
    {
        $this->failures[$date] = $exception;

        return $this;
    }

    /** テスト用：この日付の日足を 0 件で返す */
    public function emptyOn(string $date): self
    {
        $this->emptyDates[] = $date;

        return $this;
    }

    /** テスト用：日足を返す直前に呼ばれる処理（途中で中止要求を出すなど） */
    public function onDailyQuotes(callable $hook): self
    {
        $this->dailyQuotesHook = $hook;

        return $this;
    }

    /** テスト用：呼ばれたメソッドの記録 */
    public function calls(): array
    {
        return $this->calls;
    }

    public function listedStocks(?string $date = null): array
    {
        $this->simulateRequest($date === null ? 'listedStocks' : "listedStocks:{$date}");

        return array_map(function (array $stock) {
            unset($stock['base']);

            return $stock;
        }, self::STOCKS);
    }

    public function tradingCalendar(string $from, string $to): array
    {
        $this->simulateRequest("tradingCalendar:{$from}:{$to}");

        $days = [];
        for ($d = CarbonImmutable::parse($from); $d->lte(CarbonImmutable::parse($to)); $d = $d->addDay()) {
            $days[$d->toDateString()] = $this->isBusinessDay($d);
        }

        return $days;
    }

    public function dailyQuotes(string $date): array
    {
        if ($this->dailyQuotesHook !== null) {
            ($this->dailyQuotesHook)($date);
        }

        $this->simulateRequest("dailyQuotes:{$date}");

        if (isset($this->failures[$date])) {
            throw $this->failures[$date];
        }

        if (in_array($date, $this->emptyDates, true) || ! $this->isBusinessDay(CarbonImmutable::parse($date))) {
            return [];
        }

        return array_map(fn (array $stock) => $this->quote($stock, $date), self::STOCKS);
    }

    public function dailyQuotesByCode(string $code, string $from, string $to): array
    {
        $this->simulateRequest("dailyQuotesByCode:{$code}");

        $stock = collect(self::STOCKS)->firstWhere('code', $code);
        if ($stock === null) {
            return [];
        }

        $rows = [];
        for ($d = CarbonImmutable::parse($from); $d->lte(CarbonImmutable::parse($to)); $d = $d->addDay()) {
            if ($this->isBusinessDay($d)) {
                $rows[] = $this->quote($stock, $d->toDateString());
            }
        }

        return $rows;
    }

    public function topixDaily(string $from, string $to): array
    {
        $this->simulateRequest("topixDaily:{$from}:{$to}");
        if (isset($this->failures['topix'])) {
            throw $this->failures['topix'];
        }

        $rows = [];
        for ($d = CarbonImmutable::parse($from); $d->lte(CarbonImmutable::parse($to)); $d = $d->addDay()) {
            if ($this->isBusinessDay($d)) {
                $close = round(2000 * (1 + 0.0004 * ((int) ($d->timestamp / 86400) % 1000)), 2);
                $rows[] = ['date' => $d->toDateString(), 'open' => $close - 5, 'high' => $close + 10, 'low' => $close - 10, 'close' => $close];
            }
        }

        return $rows;
    }

    /**
     * 営業日ごとに 2 件の開示（10010 の決算短信と、10020 の業績予想の修正）。
     * テスト用に addFinsSummary() で開示を足せる（訂正開示など）
     */
    public function finsSummary(string $date): array
    {
        $this->simulateRequest("finsSummary:{$date}");
        if (isset($this->failures['fins'])) {
            throw $this->failures['fins'];
        }

        $items = $this->extraFins[$date] ?? [];
        if ($this->isBusinessDay(CarbonImmutable::parse($date))) {
            $no = str_replace('-', '', $date);
            $items[] = ['DiscDate' => $date, 'DiscTime' => '15:00:00', 'Code' => '10010', 'DiscNo' => "{$no}000001", 'DocType' => 'FYFinancialStatements_Consolidated_JP', 'CurPerType' => 'FY', 'CurFYSt' => '2025-04-01', 'CurFYEn' => '2026-03-31', 'NP' => '1000000000', 'EPS' => '50.5'];
            $items[] = ['DiscDate' => $date, 'DiscTime' => '16:00:00', 'Code' => '10020', 'DiscNo' => "{$no}000002", 'DocType' => 'EarnForecastRevision', 'CurPerType' => 'FY', 'CurFYSt' => '', 'CurFYEn' => '', 'NP' => '', 'FNP' => '-200000000'];
        }

        $mapper = new JQuantsResponseMapper;

        return array_map(fn ($item) => $mapper->finsSummary($item), $items);
    }

    /** テスト用：この開示日に返す開示を足す（API の項目名のまま） */
    public function addFinsSummary(string $date, array $item): self
    {
        $this->extraFins[$date][] = $item;

        return $this;
    }

    private function isBusinessDay(CarbonImmutable $d): bool
    {
        if ($d->isWeekend()) {
            return false;
        }

        $md = $d->format('m-d');

        return ! in_array($md, ['12-31', '01-01', '01-02', '01-03'], true);
    }

    /**
     * 決まった計算式でダミーの日足を作る（調整後の値として滑らかに動くようにする）
     */
    private function quote(array $stock, string $date): array
    {
        $dayNumber = (int) (CarbonImmutable::parse($date)->timestamp / 86400);
        $seed = (int) $stock['code'];
        // 調整後ベースの価格（緩やかな上昇トレンド＋波）
        $adjusted = $stock['base'] * (1 + 0.0004 * ($dayNumber % 1000)) * (1 + 0.05 * sin(($dayNumber + $seed) / 9));

        $isSplitStock = $stock['code'] === self::SPLIT_CODE;
        $beforeSplit = $isSplitStock && $date < self::SPLIT_DATE;
        // 分割前の調整前価格は調整後価格の 2 倍
        $raw = $beforeSplit ? $adjusted * 2 : $adjusted;
        $close = round($raw, 1);
        $volume = 10000 + ($seed + $dayNumber * 37) % 50000;
        $volume = $beforeSplit ? intdiv($volume, 2) : $volume;

        return [
            'code' => $stock['code'],
            'date' => $date,
            'open' => round($raw * 0.995, 1),
            'high' => round($raw * 1.012, 1),
            'low' => round($raw * 0.985, 1),
            'close' => $close,
            'volume' => $volume,
            'turnover_value' => round($close * $volume),
            'adj_factor' => ($isSplitStock && $date === self::SPLIT_DATE) ? 0.5 : 1,
            'api_adj_close' => $beforeSplit ? round($close * 0.5, 2) : $close,
        ];
    }

    private function simulateRequest(string $label): void
    {
        $this->calls[] = $label;
        $this->observer?->onWait();

        if ($this->delaySeconds > 0) {
            usleep((int) ($this->delaySeconds * 1_000_000));
        }
    }
}

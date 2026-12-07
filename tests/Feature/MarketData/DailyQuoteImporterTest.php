<?php

namespace Tests\Feature\MarketData;

use App\Models\DailyQuote;
use App\Services\MarketData\DailyQuoteImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 1日分の保存と、分割があったときの調整後価格の再計算
 */
class DailyQuoteImporterTest extends TestCase
{
    use RefreshDatabase;

    private function row(string $code, string $date, float $close, float $factor = 1, int $volume = 1000): array
    {
        return ['code' => $code, 'date' => $date, 'open' => $close, 'high' => $close, 'low' => $close, 'close' => $close,
            'volume' => $volume, 'turnover_value' => $close * $volume, 'adj_factor' => $factor, 'api_adj_close' => null];
    }

    private function adjClose(string $code, string $date): float
    {
        return (float) DailyQuote::where('code', $code)->where('date', $date)->value('adj_close');
    }

    public function test_新規登録_値が変わった行の更新_同じ行は数えない(): void
    {
        $importer = app(DailyQuoteImporter::class);

        $first = $importer->import('2025-06-02', [$this->row('10010', '2025-06-02', 100), $this->row('10020', '2025-06-02', 200)]);
        $this->assertSame([2, 2, 0], [$first->fetchedCount, $first->insertedCount, $first->updatedCount]);

        $second = $importer->import('2025-06-02', [$this->row('10010', '2025-06-02', 100), $this->row('10020', '2025-06-02', 201)]);
        $this->assertSame([2, 0, 1], [$second->fetchedCount, $second->insertedCount, $second->updatedCount]);

        $this->assertSame(2, DailyQuote::count());
        $this->assertSame(201.0, $this->adjClose('10020', '2025-06-02'));
    }

    public function test_分割日を保存したら過去の調整後価格を計算し直す(): void
    {
        $importer = app(DailyQuoteImporter::class);
        $importer->import('2025-06-06', [$this->row('10020', '2025-06-06', 2000, 1, 500)]);
        $importer->import('2025-06-09', [$this->row('10020', '2025-06-09', 2020, 1, 500)]);
        $this->assertSame(2000.0, $this->adjClose('10020', '2025-06-06'));

        $result = $importer->import('2025-06-10', [$this->row('10020', '2025-06-10', 1015, 0.5, 1000)]);

        $this->assertSame(['10020'], $result->recalculatedCodes);
        $this->assertSame(1000.0, $this->adjClose('10020', '2025-06-06'));
        $this->assertSame(1010.0, $this->adjClose('10020', '2025-06-09'));
        $this->assertSame(1015.0, $this->adjClose('10020', '2025-06-10'));
        $this->assertSame(1000.0, (float) DailyQuote::where('date', '2025-06-09')->value('adj_volume'));
        // 調整前の値と adj_factor は API の値のまま
        $this->assertSame(2020.0, (float) DailyQuote::where('date', '2025-06-09')->value('close'));
    }

    public function test_分割より後に古い日を取得しても同じ基準で計算される(): void
    {
        $importer = app(DailyQuoteImporter::class);
        $importer->import('2025-06-10', [$this->row('10020', '2025-06-10', 1015, 0.5)]);

        // 失敗していた古い日を後から取り直したケース
        $importer->import('2025-06-09', [$this->row('10020', '2025-06-09', 2020)]);

        $this->assertSame(1010.0, $this->adjClose('10020', '2025-06-09'));
        $this->assertSame(0.5, (float) DailyQuote::where('date', '2025-06-09')->value('cumulative_adj_factor'));
    }

    public function test_分割のない銘柄には影響しない(): void
    {
        $importer = app(DailyQuoteImporter::class);
        $importer->import('2025-06-09', [$this->row('10010', '2025-06-09', 500), $this->row('10020', '2025-06-09', 2020)]);
        $importer->import('2025-06-10', [$this->row('10010', '2025-06-10', 505), $this->row('10020', '2025-06-10', 1015, 0.5)]);

        $this->assertSame(500.0, $this->adjClose('10010', '2025-06-09'));
        $this->assertSame(1010.0, $this->adjClose('10020', '2025-06-09'));
    }
}

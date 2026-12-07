<?php

namespace Tests\Feature;

use App\Models\FetchRun;
use App\Services\JQuants\Exceptions\TransientException;
use App\Services\JQuants\FakeJQuantsClient;
use App\Services\JQuants\JQuantsClientInterface;
use App\Services\MarketData\FetchCoordinator;
use App\Services\MarketData\ReferenceDataImporter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * TOPIX の日足と財務サマリーの取り込み（2026-11-20、データをためておくため）
 */
class ReferenceDataTest extends TestCase
{
    use RefreshDatabase;

    private FakeJQuantsClient $fake;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-26 10:00:00');
        config(['services.jquants.fake' => true, 'services.jquants.history_years' => 1, 'services.jquants.delay_weeks' => 50, 'services.jquants.use_calendar' => true]);
        $this->fake = new FakeJQuantsClient;
        $this->app->instance(JQuantsClientInterface::class, $this->fake);
    }

    public function test_同じ開示は二度入らず訂正開示は別の行で残り全項目を持つ(): void
    {
        $importer = app(ReferenceDataImporter::class);
        $this->fake->addFinsSummary('2026-10-23', ['DiscDate' => '2026-10-23', 'DiscTime' => '18:30:00', 'Code' => '10010', 'DiscNo' => '20261023999999', 'DocType' => 'FYFinancialStatements_Consolidated_JP', 'CurPerType' => 'FY', 'CurFYSt' => '2025-04-01', 'CurFYEn' => '2026-03-31', 'NP' => '900000000']);

        $this->assertSame(3, $importer->importFinsDay('2026-10-23'));
        $this->assertSame(3, $importer->importFinsDay('2026-10-23')); // 取り直しても行は増えない
        $this->assertSame(3, DB::table('fins_summaries')->count());

        // 元の開示と訂正が、同じ銘柄の別の行で残る。全項目は raw から読める
        $this->assertSame(['1000000000', '900000000'], DB::table('fins_summaries')->where('code', '10010')->orderBy('disc_time')
            ->selectRaw("json_extract(raw, '$.NP') AS np")->pluck('np')->all());
        $row = DB::table('fins_summaries')->where('code', '10020')->first();
        $this->assertSame(['2026-10-23', '16:00:00', 'EarnForecastRevision', null], [$row->disc_date, $row->disc_time, $row->doc_type, $row->cur_fy_st]);
        $this->assertSame('-200000000', json_decode($row->raw, true)['FNP']);
    }

    public function test_データ取得のたびに増えた分だけ取り込む(): void
    {
        app(FetchCoordinator::class)->start();

        // TOPIX は表が空なので取れる一番古い日（1 年前）から今日まで
        $this->assertContains('topixDaily:2025-10-26:2026-10-26', $this->fake->calls());
        $this->assertSame(['2025-10-27', '2026-10-26'], [DB::table('topix_daily')->min('date'), DB::table('topix_daily')->max('date')]);
        // 財務サマリーは表が空なら 3 日前から（全期間はコマンドで）
        $this->assertContains('finsSummary:2026-10-23', $this->fake->calls());
        $this->assertNotContains('finsSummary:2026-10-22', $this->fake->calls());

        // 次の日：TOPIX は最後の日から、財務は最後の開示日の 3 日前から
        $this->travelTo('2026-10-28 10:00:00');
        $this->fake = new FakeJQuantsClient;
        $this->app->instance(JQuantsClientInterface::class, $this->fake);
        app(FetchCoordinator::class)->start();
        $this->assertContains('topixDaily:2026-10-26:2026-10-28', $this->fake->calls());
        $this->assertContains('finsSummary:2026-10-23', $this->fake->calls());
        $this->assertNotContains('finsSummary:2026-10-22', $this->fake->calls());
        $this->assertSame('2026-10-28', DB::table('fins_summaries')->max('disc_date'));
    }

    public function test_取り込みに失敗しても日足の取得は続ける(): void
    {
        $this->fake->failOn('topix', new TransientException('一時的なエラー'))->failOn('fins', new TransientException('一時的なエラー'));

        $run = app(FetchCoordinator::class)->start()->fresh();

        $this->assertSame(FetchRun::STATUS_COMPLETED, $run->status);
        $this->assertSame(0, DB::table('topix_daily')->count());
        $this->assertGreaterThan(0, DB::table('daily_quotes')->count());
    }

    public function test_コマンドの_full_で財務サマリーを全期間取る(): void
    {
        $this->artisan('reference:fetch --full')->assertSuccessful();

        $this->assertContains('finsSummary:2025-10-26', $this->fake->calls());
        $this->assertSame(['2025-10-27', '2026-10-26'], [DB::table('fins_summaries')->min('disc_date'), DB::table('fins_summaries')->max('disc_date')]);
        $this->assertSame('2025-10-26', app(ReferenceDataImporter::class)->earliest(CarbonImmutable::parse('2026-10-26'))->toDateString());
    }

    public function test_データ管理画面に件数と最初と最後の日を出す(): void
    {
        app(ReferenceDataImporter::class)->importTopix(CarbonImmutable::parse('2026-10-26'));

        $this->get('/data')->assertOk()->assertSee('参考データ')->assertSee('TOPIX の日足')->assertSee('2025-10-27')->assertSee('財務サマリー（開示日）');
    }
}

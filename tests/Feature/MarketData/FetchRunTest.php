<?php

namespace Tests\Feature\MarketData;

use App\Jobs\StartFetchRunJob;
use App\Models\DailyQuote;
use App\Models\FetchDate;
use App\Models\FetchRun;
use App\Models\Stock;
use App\Services\JQuants\Exceptions\AuthenticationException;
use App\Services\JQuants\Exceptions\BadRequestException;
use App\Services\JQuants\Exceptions\TransientException;
use App\Services\JQuants\FakeJQuantsClient;
use App\Services\JQuants\JQuantsClientInterface;
use App\Services\MarketData\FetchCoordinator;
use App\Services\MarketData\FetchStartException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * データ取得の流れ全体を、フェイクの API とその場で実行するキュー（sync）で確かめる
 */
class FetchRunTest extends TestCase
{
    use RefreshDatabase;

    private FakeJQuantsClient $fake;

    protected function setUp(): void
    {
        parent::setUp();

        // 取得可能期間を 2025-10-26 〜 2025-11-10 の短い期間にする（営業日 11 日）
        $this->travelTo('2026-10-26 10:00:00');
        config([
            'services.jquants.fake' => true,
            'services.jquants.history_years' => 1,
            'services.jquants.delay_weeks' => 50,
            'services.jquants.use_calendar' => true,
        ]);

        $this->fake = new FakeJQuantsClient;
        $this->app->instance(JQuantsClientInterface::class, $this->fake);
    }

    private function start(): FetchRun
    {
        return app(FetchCoordinator::class)->start()->fresh();
    }

    public function test_未取得の営業日を古い順にすべて取得して完了する(): void
    {
        $run = $this->start();

        $this->assertSame(FetchRun::STATUS_COMPLETED, $run->status);
        $this->assertSame('2025-10-26', $run->range_from);
        $this->assertSame('2025-11-10', $run->range_to);
        $this->assertSame(11, $run->target_days);
        $this->assertSame(11, $run->processed_days);
        $this->assertSame(66, $run->inserted_count); // 6 銘柄 × 11 日

        // 古い順に処理している
        $requested = array_values(array_filter($this->fake->calls(), fn ($c) => str_starts_with($c, 'dailyQuotes:')));
        $this->assertSame('dailyQuotes:2025-10-27', $requested[0]);
        $this->assertSame('dailyQuotes:2025-11-10', end($requested));

        // 休場日（土日）は holiday で、未取得に数えない
        $this->assertSame(11, FetchDate::where('status', FetchDate::STATUS_DONE)->count());
        $this->assertSame(FetchDate::STATUS_HOLIDAY, FetchDate::where('date', '2025-11-01')->value('status'));

        // 銘柄一覧と普通株判定
        $this->assertSame(6, Stock::count());
        $this->assertFalse(Stock::find('13060')->is_common_stock);
        $this->assertTrue(Stock::find('10010')->is_common_stock);
    }

    public function test_再実行しても重複せず取得済みの日はスキップする(): void
    {
        $this->start();
        $run = $this->start();

        $this->assertSame(FetchRun::STATUS_COMPLETED, $run->status);
        $this->assertSame(0, $run->target_days);
        $this->assertSame(66, DailyQuote::count());
    }

    public function test_失敗した日は記録され次の日へ進み再実行で補完できる(): void
    {
        $this->fake->failOn('2025-10-29', new TransientException('通信エラーが続いたため取得できませんでした（HTTP 503）'));

        $run = $this->start();

        $this->assertSame(FetchRun::STATUS_PARTIAL_FAILED, $run->status);
        $this->assertSame(1, $run->failed_days);
        $this->assertSame(11, $run->processed_days);
        $failed = FetchDate::where('date', '2025-10-29')->first();
        $this->assertSame(FetchDate::STATUS_FAILED, $failed->status);
        $this->assertStringContainsString('通信エラー', $failed->error_message);
        $this->assertSame(0, DailyQuote::where('date', '2025-10-29')->count());

        // 失敗が解消すれば、同じ操作で失敗日だけ取り直す
        $this->fake = new FakeJQuantsClient;
        $this->app->instance(JQuantsClientInterface::class, $this->fake);
        $rerun = $this->start();

        $this->assertSame(FetchRun::STATUS_COMPLETED, $rerun->status);
        $this->assertSame(1, $rerun->target_days);
        $this->assertSame(6, DailyQuote::where('date', '2025-10-29')->count());
    }

    public function test_認証エラーはその場で全体停止する(): void
    {
        $this->fake->failOn('2025-10-28', new AuthenticationException('API キーを確認してください（認証エラー）'));

        $run = $this->start();

        $this->assertSame(FetchRun::STATUS_FAILED, $run->status);
        $this->assertSame('API キーを確認してください（認証エラー）', $run->error_message);
        $this->assertSame(2, $run->processed_days);
        // 成功済みの日は残る
        $this->assertSame(FetchDate::STATUS_DONE, FetchDate::where('date', '2025-10-27')->value('status'));
        $this->assertSame(FetchDate::STATUS_PENDING, FetchDate::where('date', '2025-10-29')->value('status'));
    }

    public function test_3日連続で失敗したら全体停止する(): void
    {
        foreach (['2025-10-28', '2025-10-29', '2025-10-30'] as $date) {
            $this->fake->failOn($date, new TransientException('通信エラー'));
        }

        $run = $this->start();

        $this->assertSame(FetchRun::STATUS_FAILED, $run->status);
        $this->assertSame('3日連続で失敗したため停止しました', $run->error_message);
        $this->assertSame(3, $run->failed_days);
        $this->assertSame(FetchDate::STATUS_PENDING, FetchDate::where('date', '2025-10-31')->value('status'));
    }

    public function test_失敗が連続しなければ続行する(): void
    {
        foreach (['2025-10-28', '2025-10-30', '2025-11-04'] as $date) {
            $this->fake->failOn($date, new TransientException('通信エラー'));
        }

        $run = $this->start();

        $this->assertSame(FetchRun::STATUS_PARTIAL_FAILED, $run->status);
        $this->assertSame(3, $run->failed_days);
    }

    public function test_400が2日続いたら全体停止する(): void
    {
        $this->fake->failOn('2025-10-28', new BadRequestException('リクエストが不正です（HTTP 400）'));
        $this->fake->failOn('2025-10-29', new BadRequestException('リクエストが不正です（HTTP 400）'));

        $run = $this->start();

        $this->assertSame(FetchRun::STATUS_FAILED, $run->status);
        $this->assertSame(2, $run->failed_days);
    }

    public function test_営業日なのに0件の日は失敗にする(): void
    {
        // カレンダーでは営業日だが、日足が返らない日
        $this->fake->emptyOn('2025-10-28');

        $run = $this->start();

        $this->assertSame(1, $run->failed_days);
        $this->assertSame(FetchDate::STATUS_FAILED, FetchDate::where('date', '2025-10-28')->value('status'));
        $this->assertStringContainsString('0件', FetchDate::where('date', '2025-10-28')->value('error_message'));
    }

    public function test_中止すると処理中の日を未取得に戻してcancelledで止まる(): void
    {
        $this->fake->onDailyQuotes(function (string $date) {
            if ($date === '2025-10-29') {
                FetchRun::query()->update(['cancel_requested' => true]);
            }
        });

        $run = $this->start();

        $this->assertSame(FetchRun::STATUS_CANCELLED, $run->status);
        $this->assertSame(2, FetchDate::where('status', FetchDate::STATUS_DONE)->count());
        $this->assertSame(FetchDate::STATUS_PENDING, FetchDate::where('date', '2025-10-29')->value('status'));
        $this->assertSame(0, DailyQuote::where('date', '2025-10-29')->count());

        // 続きから再開できる
        $this->fake->onDailyQuotes(fn () => null);
        $this->assertSame(FetchRun::STATUS_COMPLETED, $this->start()->status);
        $this->assertSame(11, FetchDate::where('status', FetchDate::STATUS_DONE)->count());
    }

    public function test_実行中は二重に開始できない(): void
    {
        FetchRun::create(['status' => FetchRun::STATUS_RUNNING, 'started_at' => now(), 'heartbeat_at' => now()]);

        $this->expectException(FetchStartException::class);
        $this->expectExceptionMessage('データ取得を実行中です');

        app(FetchCoordinator::class)->start();
    }

    public function test_ハートビートが15分以上止まった実行は中断扱いにして新しく開始できる(): void
    {
        Queue::fake();

        $stale = FetchRun::create([
            'status' => FetchRun::STATUS_RUNNING,
            'started_at' => now()->subHour(),
            'heartbeat_at' => now()->subMinutes(16),
        ]);
        FetchDate::create(['date' => '2025-10-27', 'status' => FetchDate::STATUS_PROCESSING, 'fetch_run_id' => $stale->id]);

        $new = app(FetchCoordinator::class)->start();

        $this->assertSame(FetchRun::STATUS_FAILED, $stale->fresh()->status);
        $this->assertSame('中断されました', $stale->fresh()->error_message);
        $this->assertSame(FetchDate::STATUS_FAILED, FetchDate::where('date', '2025-10-27')->value('status'));
        $this->assertNotSame($stale->id, $new->id);
        Queue::assertPushed(StartFetchRunJob::class);
    }

    public function test_ハートビートが新しければ中断扱いにしない(): void
    {
        $run = FetchRun::create(['status' => FetchRun::STATUS_RUNNING, 'started_at' => now(), 'heartbeat_at' => now()->subMinutes(14)]);

        $this->assertSame(0, app(FetchCoordinator::class)->recoverStaleRuns());
        $this->assertSame(FetchRun::STATUS_RUNNING, $run->fresh()->status);
    }

    public function test_apiキー未設定なら開始しない(): void
    {
        config(['services.jquants.fake' => false, 'services.jquants.api_key' => null]);

        $this->expectException(FetchStartException::class);
        $this->expectExceptionMessage('API キーが未設定です');

        app(FetchCoordinator::class)->start();
    }

    public function test_カレンダーapiを使わない設定では0件の平日を休場日にする(): void
    {
        config(['services.jquants.use_calendar' => false]);
        $this->fake->emptyOn('2025-11-03'); // 文化の日

        $run = $this->start();

        $this->assertSame(FetchRun::STATUS_COMPLETED, $run->status);
        $this->assertSame(0, $run->failed_days);
        $this->assertSame(10, $run->target_days); // 平日 11 日のうち 1 日が休場日と分かった
        $this->assertSame(FetchDate::STATUS_HOLIDAY, FetchDate::where('date', '2025-11-03')->value('status'));
        $this->assertNotContains('tradingCalendar:2025-10-26:2025-11-10', $this->fake->calls());
    }
}

<?php

namespace Tests\Feature;

use App\Jobs\StartFetchRunJob;
use App\Models\FetchDate;
use App\Models\FetchRun;
use App\Services\JQuants\FakeJQuantsClient;
use App\Services\JQuants\JQuantsClientInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * ダッシュボードの表示と、データ取得の操作 API（docs/01 §8、04 §3）
 */
class DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->travelTo('2026-10-26 10:00:00');
        config([
            'services.jquants.fake' => true,
            'services.jquants.history_years' => 1,
            'services.jquants.delay_weeks' => 50,
        ]);
        $this->app->instance(JQuantsClientInterface::class, new FakeJQuantsClient);

        // ジョブは実行せず、投入されたかだけを確かめる
        Queue::fake();
    }

    /** 取得可能期間 2025-10-26 〜 2025-11-10 で実行した記録を作る */
    private function createRun(array $attributes = []): FetchRun
    {
        return FetchRun::create($attributes + [
            'status' => FetchRun::STATUS_COMPLETED,
            'range_from' => '2025-10-26',
            'range_to' => '2025-11-10',
            'started_at' => now()->subHour(),
            'finished_at' => now()->subMinutes(30),
            'heartbeat_at' => now()->subMinutes(30),
        ]);
    }

    public function test_未実行なら見込みの期間と未実行を表示する(): void
    {
        $this->get('/data')
            ->assertOk()
            ->assertSee('データ管理')
            ->assertSee('未実行')
            ->assertSee('2025-10-26')
            ->assertSee('見込み');

        $this->getJson('/fetch/status')
            ->assertOk()
            ->assertJsonPath('status.run', null)
            ->assertJsonPath('status.range', ['from' => '2025-10-26', 'to' => '2025-11-10', 'estimated' => true]);
    }

    public function test_期間内の日数を状態ごとに数え休場日と期間外は数えない(): void
    {
        $this->createRun();
        foreach ([
            ['2025-10-27', FetchDate::STATUS_DONE],
            ['2025-10-28', FetchDate::STATUS_DONE],
            ['2025-10-29', FetchDate::STATUS_PENDING],
            ['2025-10-30', FetchDate::STATUS_FAILED],
            ['2025-11-01', FetchDate::STATUS_HOLIDAY],
            ['2025-11-11', FetchDate::STATUS_FAILED],  // 期間外
            ['2025-10-24', FetchDate::STATUS_DONE],    // 期間外
        ] as [$date, $status]) {
            FetchDate::create(['date' => $date, 'status' => $status, 'error_message' => $status === FetchDate::STATUS_FAILED ? '通信エラー' : null]);
        }

        $this->getJson('/fetch/status')
            ->assertOk()
            ->assertJsonPath('status.range.estimated', false)
            ->assertJsonPath('status.counts', ['done' => 2, 'unfetched' => 2, 'failed' => 1])
            ->assertJsonPath('status.last_success_date', '2025-10-28')
            ->assertJsonPath('status.run.status_label', '完了')
            ->assertJsonPath('status.failed_dates', [['date' => '2025-10-30', 'error_message' => '通信エラー']]);
    }

    public function test_apiキー未設定なら警告を出しボタンを無効にし開始も断る(): void
    {
        config(['services.jquants.fake' => false, 'services.jquants.api_key' => null]);

        $this->get('/data')
            ->assertOk()
            ->assertSee('API キーが未設定です')
            ->assertSee('id="start-button"', false)
            ->assertSeeInOrder(['id="start-button"', 'disabled'], false);

        $this->postJson('/fetch/start')
            ->assertStatus(409)
            ->assertJsonPath('message', 'API キーが未設定です');

        $this->assertSame(0, FetchRun::count());
    }

    public function test_開始すると実行記録を作りジョブを投入する(): void
    {
        $this->postJson('/fetch/start')
            ->assertOk()
            ->assertJsonPath('message', null)
            ->assertJsonPath('status.run.is_running', true)
            ->assertJsonPath('status.run.status_label', '処理中')
            ->assertJsonPath('status.busy_reason', 'データ取得を実行中です');

        $this->assertSame(1, FetchRun::where('status', FetchRun::STATUS_RUNNING)->count());
        Queue::assertPushed(StartFetchRunJob::class);
    }

    public function test_取得中に開始すると二重起動として断る(): void
    {
        $this->createRun(['status' => FetchRun::STATUS_RUNNING, 'finished_at' => null, 'heartbeat_at' => now()]);

        $this->postJson('/fetch/start')
            ->assertStatus(409)
            ->assertJsonPath('message', 'データ取得を実行中です')
            ->assertJsonPath('status.run.is_running', true);

        $this->assertSame(1, FetchRun::count());
        Queue::assertNothingPushed();
    }

    public function test_中止すると中止要求を立てる(): void
    {
        $run = $this->createRun(['status' => FetchRun::STATUS_RUNNING, 'finished_at' => null, 'heartbeat_at' => now()]);

        $this->postJson('/fetch/cancel')
            ->assertOk()
            ->assertJsonPath('status.run.cancel_requested', true);

        $this->assertTrue($run->fresh()->cancel_requested);
    }

    public function test_実行中がなければ中止は断る(): void
    {
        $this->postJson('/fetch/cancel')
            ->assertStatus(409)
            ->assertJsonPath('message', '実行中のデータ取得はありません');
    }

    public function test_止まった実行は状況の取得時に中断扱いになる(): void
    {
        $run = $this->createRun(['status' => FetchRun::STATUS_RUNNING, 'finished_at' => null, 'heartbeat_at' => now()->subMinutes(16)]);

        $this->getJson('/fetch/status')
            ->assertOk()
            ->assertJsonPath('status.run.status', FetchRun::STATUS_FAILED)
            ->assertJsonPath('status.run.status_label', '中断されました')
            ->assertJsonPath('status.busy_reason', null);

        $this->assertSame(FetchRun::STATUS_FAILED, $run->fresh()->status);
    }

    public function test_取得中は進捗を表示する(): void
    {
        $this->createRun([
            'status' => FetchRun::STATUS_RUNNING,
            'finished_at' => null,
            'heartbeat_at' => now(),
            'target_days' => 11,
            'processed_days' => 4,
            'processing_date' => '2025-11-03',
            'retry_message' => '429 のため 60 秒待機しています',
        ]);

        $this->get('/data')
            ->assertOk()
            ->assertSee('取得中')
            ->assertSee('2025-11-03')
            ->assertSee('429 のため 60 秒待機しています')
            ->assertSee('width: 36%', false);
    }

    public function test_画面とjsonにapiキーを出さない(): void
    {
        config(['services.jquants.fake' => false, 'services.jquants.api_key' => 'secret-key-for-test']);

        $this->get('/data')->assertOk()->assertDontSee('secret-key-for-test');
        $this->getJson('/fetch/status')->assertOk()->assertDontSee('secret-key-for-test');
    }
}

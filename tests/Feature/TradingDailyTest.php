<?php

namespace Tests\Feature;

use App\Models\DailyRun;
use App\Models\FetchDate;
use App\Models\FetchRun;
use App\Models\Notification;
use App\Models\PlannedOrder;
use App\Models\Portfolio;
use App\Models\PortfolioPosition;
use App\Services\Broker\BrokerClient;
use App\Services\Broker\FakeBrokerClient;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * V2 フェーズ 4：毎日の自動実行（docs/06 §8）。夕方の流れは段ごとに進み、日足が届かなければ判定しない
 */
class TradingDailyTest extends TestCase
{
    use RefreshDatabase;

    private Portfolio $portfolio;

    private FakeBrokerClient $broker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->broker = new FakeBrokerClient;
        $this->broker->reset();
        $this->app->instance(BrokerClient::class, $this->broker);
        $this->portfolio = $this->makePortfolio();
    }

    private function evening(string $at): string
    {
        $this->artisan('trading:daily', ['kind' => 'evening', '--at' => $at])->assertSuccessful();

        return (string) DailyRun::where('kind', 'evening')->value('status');
    }

    public function test_休みの日は判定しない(): void
    {
        FetchDate::create(['date' => '2026-11-23', 'status' => FetchDate::STATUS_HOLIDAY]);
        $this->assertSame('completed', $this->evening('2026-11-23 18:00'));
        $this->assertSame('休みの日なので判定しません', DailyRun::value('message'));
        $this->assertNull($this->portfolio->fresh()->last_decision_on);
    }

    public function test_日足が届かないまま終わりの時刻を過ぎたら判定せず重いお知らせ(): void
    {
        FetchRun::create(['status' => FetchRun::STATUS_RUNNING, 'started_at' => now(), 'heartbeat_at' => now()]); // 取得中のまま
        $this->assertSame('running', $this->evening('2026-11-16 18:00'));
        $this->assertSame('running', $this->evening('2026-11-16 22:55'));
        $this->assertSame('failed', $this->evening('2026-11-16 23:00'));
        $this->assertSame(Notification::LEVEL_DANGER, Notification::where('kind', 'daily_run')->value('level'));
        $this->assertNull($this->portfolio->fresh()->last_decision_on);
        $this->assertSame(0, PlannedOrder::count());
        // 止まったあとは何もしない
        $this->evening('2026-11-16 23:05');
        $this->assertSame(1, Notification::count());
    }

    public function test_朝は締め切りを過ぎたら見送りで取り込みはログインを待つ(): void
    {
        $this->portfolio->forceFill(['last_decision_on' => '2026-11-16'])->save();
        PlannedOrder::create(['portfolio_id' => $this->portfolio->id, 'decision_date' => '2026-11-16', 'side' => 'buy', 'code' => '72030', 'shares' => 100, 'reason' => 'rank', 'rank' => 1]);

        $this->broker->configure(['available' => false]);
        $this->artisan('trading:daily', ['kind' => 'morning', '--at' => '2026-11-17 08:30'])->assertSuccessful();
        $this->assertSame('planned', PlannedOrder::value('status'));
        $this->artisan('trading:daily', ['kind' => 'morning', '--at' => '2026-11-17 08:55'])->assertSuccessful();
        $this->assertSame('skipped', PlannedOrder::value('status'));
        $this->assertSame(1, Notification::where('kind', 'skipped')->count());

        $this->artisan('trading:daily', ['kind' => 'import', '--at' => '2026-11-17 09:30'])->assertSuccessful();
        $this->assertSame('running', DailyRun::where('kind', 'import')->value('status'));
        $this->artisan('trading:daily', ['kind' => 'import', '--at' => '2026-11-17 10:30'])->assertSuccessful();
        $this->assertSame('failed', DailyRun::where('kind', 'import')->value('status'));

        $this->broker->configure(['available' => true]);
        DailyRun::where('kind', 'import')->delete();
        $this->artisan('trading:daily', ['kind' => 'import', '--at' => '2026-11-17 09:30'])->assertSuccessful();
        $this->assertSame('completed', DailyRun::where('kind', 'import')->value('status'));
        $this->assertTrue((bool) DB::table('broker_snapshots')->where('scope', 'live')->value('matched'));
    }

    public function test_終わりの時刻ちょうどの回も動く(): void
    {
        $due = function (string $at, string $kind): bool {
            Carbon::setTestNow(Carbon::parse($at, 'Asia/Tokyo'));
            // between は登録したときの時刻で判定するので、その時刻で登録し直す（スケジューラは毎分 routes/console.php を読み直す）
            $this->app->instance(Schedule::class, new Schedule('Asia/Tokyo'));
            \Illuminate\Support\Facades\Schedule::clearResolvedInstances();
            require base_path('routes/console.php');
            $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command ?? '', "trading:daily {$kind}"));

            return $event->isDue(app()) && $event->filtersPass(app());
        };
        $this->assertTrue($due('2026-11-16 23:00', 'evening'));   // 締め切りの判定をする回
        $this->assertFalse($due('2026-11-16 23:05', 'evening'));
        $this->assertTrue($due('2026-11-17 08:55', 'morning'));   // 見送りにする回
        $this->assertTrue($due('2026-11-17 10:30', 'import'));
        $this->assertFalse($due('2026-11-21 18:00', 'evening'));  // 土曜
        Carbon::setTestNow();
    }

    public function test_一度も判定していない運用でも朝の送信は落ちない(): void
    {
        $this->assertNull($this->portfolio->last_decision_on);
        $this->artisan('trading:daily', ['kind' => 'morning', '--at' => '2026-11-19 08:55'])->assertSuccessful();
        $this->assertSame('completed', DailyRun::where('kind', 'morning')->value('status'));
    }
}


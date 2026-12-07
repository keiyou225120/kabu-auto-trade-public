<?php

namespace Tests\Feature\JQuants;

use App\Services\JQuants\Exceptions\AuthenticationException;
use App\Services\JQuants\Exceptions\BadRequestException;
use App\Services\JQuants\Exceptions\InvalidResponseException;
use App\Services\JQuants\Exceptions\RateLimitExceededException;
use App\Services\JQuants\Exceptions\TransientException;
use App\Services\JQuants\JQuantsClient;
use App\Services\JQuants\JQuantsResponseMapper;
use App\Services\JQuants\RateLimiter;
use App\Services\JQuants\RetryPolicy;
use App\Services\JQuants\Waiter;
use App\Services\JQuants\WaitObserver;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Tests\Support\FakeClock;
use Tests\TestCase;

/**
 * 本物のクライアントを、HTTP 通信だけ偽物（Http::fake）にしてテストする
 */
class JQuantsClientTest extends TestCase
{
    private FakeClock $clock;

    private Factory $http;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new FakeClock;
        $this->http = new Factory;
    }

    private function client(?WaitObserver $observer = null): JQuantsClient
    {
        $waiter = new Waiter($this->clock);
        $client = new JQuantsClient(
            http: $this->http,
            rateLimiter: new RateLimiter($this->clock, $waiter, new Repository(new ArrayStore), 13),
            retryPolicy: new RetryPolicy,
            waiter: $waiter,
            mapper: new JQuantsResponseMapper,
            apiKey: 'test-key',
            baseUrl: 'https://api.example.test/v2',
        );
        $client->setObserver($observer);

        return $client;
    }

    private function bar(string $code, string $date = '2025-06-02'): array
    {
        return ['Date' => $date, 'Code' => $code, 'O' => 100, 'H' => 110, 'L' => 90, 'C' => 105, 'Vo' => 1000, 'Va' => 105000, 'AdjFactor' => 1, 'AdjC' => 105];
    }

    public function test_pagination_keyが無くなるまで取得しapiキーをヘッダーに付ける(): void
    {
        $this->http->fakeSequence()
            ->push(['data' => [$this->bar('10010')], 'pagination_key' => 'next1'])
            ->push(['data' => [$this->bar('10020')], 'pagination_key' => 'next2'])
            ->push(['data' => [$this->bar('10030')]]);

        $rows = $this->client()->dailyQuotes('2025-06-02');

        $this->assertSame(['10010', '10020', '10030'], array_column($rows, 'code'));
        $this->assertSame('2025-06-02', $rows[0]['date']);

        $requests = $this->http->recorded();
        $this->assertCount(3, $requests);
        /** @var Request $second */
        $second = $requests[1][0];
        $this->assertSame('test-key', $second->header('x-api-key')[0]);
        $this->assertStringContainsString('pagination_key=next1', $second->url());
        $this->assertStringContainsString('date=2025-06-02', $second->url());

        // ページングの追加リクエストも 13 秒間隔
        $this->assertEqualsWithDelta(26.0, $this->clock->totalSlept(), 0.001);
    }

    public function test_429は60秒_120秒待って再試行し成功すれば通常に戻る(): void
    {
        $this->http->fakeSequence()
            ->pushStatus(429)
            ->pushStatus(429)
            ->push(['data' => [$this->bar('10010')]]);

        $observer = $this->observer();
        $rows = $this->client($observer)->dailyQuotes('2025-06-02');

        $this->assertCount(1, $rows);
        $this->assertCount(2, $observer->retries);
        $this->assertStringContainsString('60秒', $observer->retries[0]);
        $this->assertStringContainsString('120秒', $observer->retries[1]);
        $this->assertTrue($observer->recovered);
        // 60 + 120 秒の待機 ＋ 13 秒間隔（再試行の待機中に 13 秒は過ぎているので追加の待ちはない）
        $this->assertEqualsWithDelta(180.0, $this->clock->totalSlept(), 0.001);
    }

    public function test_429が続けば3回再試行した後に諦める(): void
    {
        $this->http->fake(fn () => $this->http->response('', 429));

        $this->expectException(RateLimitExceededException::class);

        try {
            $this->client()->dailyQuotes('2025-06-02');
        } finally {
            $this->assertCount(4, $this->http->recorded()); // 初回 + 再試行 3 回
        }
    }

    public function test_5xxが続けば3回再試行した後に諦める(): void
    {
        $this->http->fake(fn () => $this->http->response('', 503));

        $this->expectException(TransientException::class);

        try {
            $this->client()->dailyQuotes('2025-06-02');
        } finally {
            $this->assertCount(4, $this->http->recorded());
        }
    }

    public function test_401は再試行せず認証エラー(): void
    {
        $this->http->fake(fn () => $this->http->response(['message' => 'invalid'], 401));

        $this->expectException(AuthenticationException::class);

        try {
            $this->client()->dailyQuotes('2025-06-02');
        } finally {
            $this->assertCount(1, $this->http->recorded());
        }
    }

    public function test_400は再試行せず不正リクエスト(): void
    {
        $this->http->fake(fn () => $this->http->response(['message' => 'bad'], 400));

        $this->expectException(BadRequestException::class);
        $this->client()->dailyQuotes('2025-06-02');
    }

    public function test_dataが無いレスポンスは形式異常(): void
    {
        $this->http->fake(fn () => $this->http->response(['foo' => 'bar']));

        $this->expectException(InvalidResponseException::class);
        $this->client()->dailyQuotes('2025-06-02');
    }

    public function test_例外メッセージにapiキーを含めない(): void
    {
        $this->http->fake(fn () => $this->http->response('', 401));

        try {
            $this->client()->dailyQuotes('2025-06-02');
            $this->fail('例外が発生しませんでした');
        } catch (AuthenticationException $e) {
            $this->assertStringNotContainsString('test-key', $e->getMessage());
        }
    }

    public function test_銘柄一覧とカレンダーをアプリ側の項目名に変換する(): void
    {
        $this->http->fakeSequence()
            ->push(['data' => [['Date' => '2026-01-05', 'Code' => '72030', 'CoName' => 'トヨタ自動車', 'Mkt' => '0111', 'MktNm' => 'プライム', 'S17' => '6', 'S33' => '3700', 'ScaleCat' => 'TOPIX Core30']]])
            ->push(['data' => [['Date' => '2026-01-02', 'HolDiv' => '0'], ['Date' => '20260105', 'HolDiv' => '1']]]);

        $client = $this->client();
        $stocks = $client->listedStocks();
        $calendar = $client->tradingCalendar('2026-01-02', '2026-01-05');

        $this->assertSame('72030', $stocks[0]['code']);
        $this->assertSame('0111', $stocks[0]['market_code']);
        $this->assertSame('3700', $stocks[0]['sector33_code']);
        $this->assertSame(['2026-01-02' => false, '2026-01-05' => true], $calendar);
    }

    private function observer(): WaitObserver
    {
        return new class implements WaitObserver
        {
            public array $retries = [];

            public bool $recovered = false;

            public function onWait(): void {}

            public function onRetry(string $message): void
            {
                $this->retries[] = $message;
            }

            public function onRecovered(): void
            {
                $this->recovered = true;
            }
        };
    }
}

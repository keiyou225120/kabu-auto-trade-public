<?php

namespace App\Services\JQuants;

use App\Services\JQuants\Exceptions\AuthenticationException;
use App\Services\JQuants\Exceptions\BadRequestException;
use App\Services\JQuants\Exceptions\InvalidResponseException;
use App\Services\JQuants\Exceptions\RateLimitExceededException;
use App\Services\JQuants\Exceptions\TransientException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;

/**
 * J-Quants API（V2）の本物のクライアント。
 *
 * - すべてのリクエスト（ページングの追加分も）を RateLimiter に通して 13 秒間隔を守る
 * - 429・通信エラー・5xx は RetryPolicy に従って待ってから再試行する
 * - API キーはヘッダーにだけ付け、ログや例外メッセージには出さない
 */
final class JQuantsClient implements JQuantsClientInterface
{
    private ?WaitObserver $observer = null;

    public function __construct(
        private readonly Http $http,
        private readonly RateLimiter $rateLimiter,
        private readonly RetryPolicy $retryPolicy,
        private readonly Waiter $waiter,
        private readonly JQuantsResponseMapper $mapper,
        private readonly string $apiKey,
        private readonly string $baseUrl = 'https://api.jquants.com/v2',
        private readonly int $timeoutSeconds = 60,
    ) {}

    public function setObserver(?WaitObserver $observer): void
    {
        $this->observer = $observer;
    }

    /** @param  string|null  $date  過去の日の一覧（その日の市場区分つき。過去 5 年まで。2026-11-18） */
    public function listedStocks(?string $date = null): array
    {
        return array_map(fn ($item) => $this->mapper->stock($item), $this->getAllPages('/equities/master', $date === null ? [] : ['date' => $date]));
    }

    public function tradingCalendar(string $from, string $to): array
    {
        $days = [];
        foreach ($this->getAllPages('/markets/calendar', ['from' => $from, 'to' => $to]) as $item) {
            [$date, $isBusinessDay] = $this->mapper->calendarDay($item);
            $days[$date] = $isBusinessDay;
        }
        ksort($days);

        return $days;
    }

    public function dailyQuotes(string $date): array
    {
        return array_map(fn ($item) => $this->mapper->dailyQuote($item), $this->getAllPages('/equities/bars/daily', ['date' => $date]));
    }

    public function dailyQuotesByCode(string $code, string $from, string $to): array
    {
        return array_map(
            fn ($item) => $this->mapper->dailyQuote($item),
            $this->getAllPages('/equities/bars/daily', ['code' => $code, 'from' => $from, 'to' => $to]),
        );
    }

    public function topixDaily(string $from, string $to): array
    {
        return array_map(fn ($item) => $this->mapper->topixDay($item), $this->getAllPages('/indices/bars/daily/topix', ['from' => $from, 'to' => $to]));
    }

    public function finsSummary(string $date): array
    {
        return array_map(fn ($item) => $this->mapper->finsSummary($item), $this->getAllPages('/fins/summary', ['date' => $date]));
    }

    /**
     * pagination_key が返らなくなるまで同じ条件で繰り返し取得する
     *
     * @return array<int, array<string, mixed>>
     */
    private function getAllPages(string $path, array $query = []): array
    {
        $items = [];
        $paginationKey = null;

        do {
            $pageQuery = $paginationKey === null ? $query : $query + ['pagination_key' => $paginationKey];
            $body = $this->requestWithRetry($path, $pageQuery);

            if (! isset($body['data']) || ! is_array($body['data'])) {
                throw new InvalidResponseException('レスポンスに data がありません');
            }

            array_push($items, ...array_values($body['data']));
            $paginationKey = $body['pagination_key'] ?? null;
        } while ($paginationKey !== null && $paginationKey !== '');

        return $items;
    }

    /**
     * 1回分のリクエスト（再試行を含む）
     *
     * @return array<string, mixed>
     */
    private function requestWithRetry(string $path, array $query): array
    {
        $retries = [RetryPolicy::KIND_RATE_LIMIT => 0, RetryPolicy::KIND_TRANSIENT => 0];

        while (true) {
            $this->rateLimiter->waitForSlot($this->observer);

            try {
                $response = $this->http
                    ->withHeaders(['x-api-key' => $this->apiKey])
                    ->acceptJson()
                    ->timeout($this->timeoutSeconds)
                    ->get(rtrim($this->baseUrl, '/').$path, $query);
                $kind = $this->classify($response, $path);
                $reason = 'HTTP '.$response->status();
            } catch (ConnectionException $e) {
                $kind = RetryPolicy::KIND_TRANSIENT;
                $reason = '通信エラー';
                $response = null;
                Log::warning('J-Quants 通信エラー', ['path' => $path, 'message' => $e->getMessage()]);
            }

            if ($kind === null) {
                if ($retries[RetryPolicy::KIND_RATE_LIMIT] + $retries[RetryPolicy::KIND_TRANSIENT] > 0) {
                    $this->observer?->onRecovered();
                }

                $json = $response->json();
                if (! is_array($json)) {
                    throw new InvalidResponseException('レスポンスが JSON ではありません');
                }

                return $json;
            }

            $retries[$kind]++;
            $wait = $this->retryPolicy->waitSeconds($kind, $retries[$kind]);

            if ($wait === null) {
                throw $kind === RetryPolicy::KIND_RATE_LIMIT
                    ? new RateLimitExceededException('利用制限（429）が続いたため取得できませんでした')
                    : new TransientException("通信エラーが続いたため取得できませんでした（{$reason}）");
            }

            $label = $kind === RetryPolicy::KIND_RATE_LIMIT ? '利用制限（429）' : $reason;
            $this->observer?->onRetry("{$label}のため{$wait}秒待って再試行します（{$retries[$kind]}/{$this->retryPolicy->maxRetries($kind)}回目）");
            Log::warning('J-Quants 再試行', ['path' => $path, 'reason' => $reason, 'wait' => $wait, 'retry' => $retries[$kind]]);
            $this->waiter->wait($wait, $this->observer);
        }
    }

    /**
     * レスポンスを分類する。成功なら null、再試行対象なら種類を返し、再試行しないエラーは例外を投げる
     */
    private function classify(Response $response, string $path): ?string
    {
        $status = $response->status();

        if ($response->successful()) {
            return null;
        }

        if ($status === 429) {
            return RetryPolicy::KIND_RATE_LIMIT;
        }

        if ($status >= 500) {
            return RetryPolicy::KIND_TRANSIENT;
        }

        // エラー本文はログにだけ残す（キーは含まれない）
        Log::error('J-Quants エラー応答', ['path' => $path, 'status' => $status, 'body' => mb_substr($response->body(), 0, 500)]);

        if ($status === 401 || $status === 403) {
            throw new AuthenticationException('API キーを確認してください（認証エラー）');
        }

        throw new BadRequestException("リクエストが不正です（HTTP {$status}）");
    }
}

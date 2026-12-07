<?php

namespace App\Providers;

use App\Domain\MarketData\AdjustedPriceCalculator;
use App\Services\Broker\BrokerClient;
use App\Services\Broker\KabuStationClient;
use App\Services\JQuants\Clock;
use App\Services\JQuants\FakeJQuantsClient;
use App\Services\JQuants\JQuantsClient;
use App\Services\JQuants\JQuantsClientInterface;
use App\Services\JQuants\JQuantsResponseMapper;
use App\Services\JQuants\RateLimiter;
use App\Services\JQuants\RetryPolicy;
use App\Services\JQuants\SystemClock;
use App\Services\JQuants\Waiter;
use App\Support\Format;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\AliasLoader;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(Clock::class, SystemClock::class);

        $this->app->bind(AdjustedPriceCalculator::class, fn () => new AdjustedPriceCalculator(
            (bool) config('services.jquants.adjust_same_day'),
        ));

        // 証券会社（docs/06 §6・§9）：本番の運用の相手はいつも本物（kabuステーション）。試運転・確かめの作り物は Brokers が運用の種類で選ぶ
        // （設定 KABU_FAKE での差し替えは 2026-11-24 にやめた。証券会社の相手は運用ごとに決まるため）
        $this->app->singleton(BrokerClient::class, function (Application $app) {
            $config = config('services.kabu');

            return new KabuStationClient($app->make(Http::class), (string) $config['base_url'], (string) $config['api_password'], $config, (int) $config['timeout_seconds']);
        });

        // 設定（JQUANTS_FAKE）で本物とフェイクを差し替える
        $this->app->singleton(JQuantsClientInterface::class, function (Application $app) {
            $config = config('services.jquants');

            if ($config['fake']) {
                return new FakeJQuantsClient((float) $config['fake_delay_seconds']);
            }

            $clock = $app->make(Clock::class);
            $waiter = new Waiter($clock);

            return new JQuantsClient(
                http: $app->make(Http::class),
                rateLimiter: new RateLimiter($clock, $waiter, Cache::store(), (float) $config['request_interval_seconds']),
                retryPolicy: new RetryPolicy,
                waiter: $waiter,
                mapper: new JQuantsResponseMapper,
                apiKey: (string) $config['api_key'],
                baseUrl: (string) $config['base_url'],
                timeoutSeconds: (int) $config['timeout_seconds'],
            );
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Blade で金額・損益の書式を Format::yen(...) のように短く書けるようにする
        AliasLoader::getInstance()->alias('Format', Format::class);
    }
}

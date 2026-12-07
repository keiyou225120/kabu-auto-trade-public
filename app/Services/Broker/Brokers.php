<?php

namespace App\Services\Broker;

use App\Models\Portfolio;

/**
 * 運用ごとの証券会社の相手（docs/06 §9、2026-11-24）。本番の運用は本物（kabuステーション）、
 * 試運転は作り物の trial 口座、try-broker の確かめは作り物の check 口座。本番と試運転を同時に回せる
 */
final class Brokers
{
    /** @var array<string, FakeBrokerClient> */
    private array $fakes = [];

    public function __construct(private readonly BrokerClient $live) {}

    public function live(): BrokerClient
    {
        return $this->live;
    }

    public function fake(string $account): FakeBrokerClient
    {
        return $this->fakes[$account] ??= new FakeBrokerClient($account);
    }

    public function for(Portfolio $portfolio): BrokerClient
    {
        return match ($portfolio->kind) {
            Portfolio::KIND_LIVE => $this->live,
            Portfolio::KIND_CHECK => $this->fake(FakeBrokerClient::ACCOUNT_CHECK),
            default => $this->fake(FakeBrokerClient::ACCOUNT_TRIAL),
        };
    }

    /** 本番の相手（kabuステーション）の API パスワードが設定されているか。なければ画面に「未設定」と出す */
    public function liveConfigured(): bool
    {
        return ! $this->live instanceof KabuStationClient || $this->live->isConfigured();
    }
}

<?php

namespace App\Services\Broker;

/**
 * 証券会社とのやり取りの約束ごと（docs/06 §6）。本物（KabuStationClient）と作り物（FakeBrokerClient）がある。
 * テストと口座開設前の確かめは作り物で行い、本物は検証用窓口（18081）で確かめてから本番（18080）に切り替える
 */
interface BrokerClient
{
    /** kabuステーションにログインしていて、API が使えるか（トークンが取れるか） */
    public function isAvailable(): bool;

    /**
     * 現物の寄成注文を送る
     *
     * @param  string  $side  'buy' / 'sell'
     * @return string 受付注文番号
     *
     * @throws BrokerOrderRejected 注文が受け付けられなかった（余力不足・売買停止・パラメータ不正など）
     * @throws BrokerUnavailable ログインしていない・つながらない
     */
    public function sendOrder(string $code, string $side, int $shares): string;

    /**
     * 注文の状況（約定を含む）
     *
     * @throws BrokerUnavailable
     */
    public function order(string $orderId): ?BrokerOrder;

    /**
     * 現物の持ち株（銘柄コード 4 桁 => 株数。特定口座の分）
     *
     * @return array<string, int>
     *
     * @throws BrokerUnavailable
     */
    public function positions(): array;

    /**
     * 現物買付可能額（円）
     *
     * @throws BrokerUnavailable
     */
    public function cash(): float;

    /**
     * 持ち株の時価の合計（円。現物の買い建て全部。アプリの帳簿の外で買った分も入る）。口座の目安（買付余力 ＋ 時価）に使う
     *
     * @throws BrokerUnavailable
     */
    public function holdingsValue(): float;
}

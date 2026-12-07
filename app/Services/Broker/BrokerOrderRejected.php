<?php

namespace App\Services\Broker;

use RuntimeException;

/** 注文が受け付けられなかった（証券会社の結果コードと、日本語の理由。パスワード・トークンは含めない） */
final class BrokerOrderRejected extends RuntimeException
{
    /** kabuステーションの結果コード「可能額不正エラー」（余力不足） */
    public const INSUFFICIENT_FUNDS = 21;

    public function __construct(public readonly int $resultCode, string $message)
    {
        parent::__construct($message);
    }

    public function isInsufficientFunds(): bool
    {
        return $this->resultCode === self::INSUFFICIENT_FUNDS;
    }
}

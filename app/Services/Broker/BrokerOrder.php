<?php

namespace App\Services\Broker;

/** 証券会社の注文 1 つの状況（GET /orders の 1 件を、使う項目だけにしたもの） */
final class BrokerOrder
{
    /**
     * @param  bool  $finished  終了した（全約定・一部約定で失効・取消・発注エラー・期限切れ）。kabuステーションの State 5
     * @param  list<array{price: float, qty: int}>  $executions  約定（明細の RecType 8）
     */
    public function __construct(
        public readonly string $id,
        public readonly int $orderQty,
        public readonly int $filledQty,
        public readonly bool $finished,
        public readonly array $executions,
    ) {}

    /** 約定値（約定の数量で重みを付けた平均）。約定がなければ null */
    public function averagePrice(): ?float
    {
        $qty = array_sum(array_column($this->executions, 'qty'));

        return $qty === 0 ? null : array_sum(array_map(fn ($e) => $e['price'] * $e['qty'], $this->executions)) / $qty;
    }
}

<?php

namespace App\Services\Broker;

use RuntimeException;

/** 証券会社とつながらない（kabuステーションが起動していない・ログインしていない・通信エラー） */
final class BrokerUnavailable extends RuntimeException {}

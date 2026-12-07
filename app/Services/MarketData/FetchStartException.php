<?php

namespace App\Services\MarketData;

/**
 * 取得を開始できない理由（画面・コマンドにそのまま表示してよい短い日本語）
 */
class FetchStartException extends \RuntimeException {}
